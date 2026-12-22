<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Unit\Cache;

use ChamberOrchestra\ViewBundle\Cache\ViewResponseCache;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

final class ViewResponseCacheTest extends TestCase
{
    public function testProducesAndStoresOnMissThenServesFromCache(): void
    {
        $cache = new ViewResponseCache(new ArrayAdapter());

        $produced = 0;
        $produce = static function () use (&$produced): string {
            ++$produced;

            return '{"data":{"id":1}}';
        };

        self::assertSame('{"data":{"id":1}}', $cache->get('sig-1', null, $produce));
        self::assertSame('{"data":{"id":1}}', $cache->get('sig-1', null, $produce));
        self::assertSame(1, $produced, 'Second call must be served from cache without producing');
    }

    public function testDifferentSignaturesDoNotCollide(): void
    {
        $cache = new ViewResponseCache(new ArrayAdapter());

        self::assertSame('{"v":1}', $cache->get('sig-1', null, static fn (): string => '{"v":1}'));
        self::assertSame('{"v":2}', $cache->get('sig-2', null, static fn (): string => '{"v":2}'));
    }

    public function testSignatureWithPsr6ReservedCharactersIsAccepted(): void
    {
        $cache = new ViewResponseCache(new ArrayAdapter());
        $signature = 'user{1}@2024-01-01T00:00:00/rev(3)';

        self::assertSame('{"ok":true}', $cache->get($signature, null, static fn (): string => '{"ok":true}'));
        self::assertSame('{"ok":true}', $cache->get($signature, null, static fn (): string => '{"changed":true}'));
    }

    public function testWithoutPoolEveryCallProduces(): void
    {
        $cache = new ViewResponseCache();

        $produced = 0;
        $produce = static function () use (&$produced): string {
            ++$produced;

            return '{}';
        };

        $cache->get('sig-1', null, $produce);
        $cache->get('sig-1', null, $produce);

        self::assertSame(2, $produced);
    }

    public function testTtlExpiresEntries(): void
    {
        $cache = new ViewResponseCache(new ArrayAdapter());

        $cache->get('sig-1', -1, static fn (): string => '{"v":1}');

        self::assertSame('{"v":2}', $cache->get('sig-1', -1, static fn (): string => '{"v":2}'), 'Expired entry must be reproduced');
    }

    public function testDefaultTtlAppliesWhenNoExplicitTtlIsGiven(): void
    {
        $cache = new ViewResponseCache(new ArrayAdapter(), defaultTtl: -1);

        $cache->get('sig-1', null, static fn (): string => '{"v":1}');

        self::assertSame('{"v":2}', $cache->get('sig-1', null, static fn (): string => '{"v":2}'), 'Entry stored with the default TTL must expire');
    }

    public function testExplicitTtlOverridesDefaultTtl(): void
    {
        $cache = new ViewResponseCache(new ArrayAdapter(), defaultTtl: -1);

        $cache->get('sig-1', 3600, static fn (): string => '{"v":1}');

        self::assertSame('{"v":1}', $cache->get('sig-1', 3600, static fn (): string => '{"v":2}'), 'Entry stored with an explicit TTL must remain cached');
    }

    public function testJsonEntriesAlwaysExpireAfterOneDayByDefault(): void
    {
        $cache = new ViewResponseCache($this->createPoolExpecting(ViewResponseCache::DEFAULT_TTL_SECONDS));

        $cache->get('sig-1', null, static fn (): string => '{}');
    }

    public function testNormalizedEntriesAlwaysExpireAfterOneDayByDefault(): void
    {
        $cache = new ViewResponseCache($this->createPoolExpecting(ViewResponseCache::DEFAULT_TTL_SECONDS));

        $cache->getNormalized('sig-1', null, static fn (): array => []);
    }

    public function testNormalizedEntriesAreSeparatedByFormatAndContext(): void
    {
        $cache = new ViewResponseCache(new ArrayAdapter());
        $produce = static fn (string $v): \Closure => static fn (): string => $v;

        self::assertSame('a', $cache->getNormalized('sig', null, $produce('a'), 'json', ['groups' => ['public']]));
        self::assertSame('b', $cache->getNormalized('sig', null, $produce('b'), 'json', ['groups' => ['admin']]));
        self::assertSame('c', $cache->getNormalized('sig', null, $produce('c'), 'xml', ['groups' => ['public']]));
        self::assertSame('d', $cache->getNormalized('sig', null, $produce('d'), 'json'));

        // same format and context (key order is irrelevant) is a hit
        self::assertSame('a', $cache->getNormalized('sig', null, $produce('x'), 'json', ['groups' => ['public']]));
        self::assertSame('e', $cache->getNormalized('sig', null, $produce('e'), 'json', ['a' => 1, 'b' => 2]));
        self::assertSame('e', $cache->getNormalized('sig', null, $produce('x'), 'json', ['b' => 2, 'a' => 1]));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function unsupportedContextValues(): iterable
    {
        yield 'closure' => [static fn (): int => 1];
        yield 'object' => [new \stdClass()];
        yield 'nested object' => [['x' => ['y' => new \stdClass()]]];
        yield 'resource' => [\fopen('php://memory', 'r')];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unsupportedContextValues')]
    public function testNormalizedEntryWithUnsupportedContextIsNeverCached(mixed $value): void
    {
        $cache = new ViewResponseCache(new ArrayAdapter());
        $produced = 0;
        $produce = static function () use (&$produced): int {
            return ++$produced;
        };

        $cache->getNormalized('sig', null, $produce, 'json', ['k' => $value]);
        $cache->getNormalized('sig', null, $produce, 'json', ['k' => $value]);

        self::assertSame(2, $produced);
    }

    public function testUnsupportedContextPreservesReferencesAndNeverProducesACacheEntry(): void
    {
        $cache = new ViewResponseCache(new ArrayAdapter());
        $callback = static fn (): string => 'custom';
        $original = $callback;
        $context = ['callbacks' => ['title' => &$callback]];

        self::assertSame('one', $cache->getNormalized('sig', null, static fn (): string => 'one', 'json', $context));
        self::assertSame($original, $callback);
        self::assertSame('two', $cache->getNormalized('sig', null, static fn (): string => 'two', 'json', $context));
        self::assertSame('three', $cache->getNormalized('sig', null, static fn (): string => 'three', 'json', $context));
    }

    public function testRecursiveContextBypassesTheCacheButSharedListsRemainCacheable(): void
    {
        $cache = new ViewResponseCache(new ArrayAdapter());
        $context = [];
        $context['self'] = &$context;
        self::assertSame(1, $cache->getNormalized('sig', null, static fn (): int => 1, 'json', $context));
        self::assertSame(2, $cache->getNormalized('sig', null, static fn (): int => 2, 'json', $context));

        $groups = ['public'];
        $shared = ['a' => &$groups, 'b' => &$groups];
        self::assertSame(3, $cache->getNormalized('sig', null, static fn (): int => 3, 'json', $shared));
        self::assertSame(3, $cache->getNormalized('sig', null, static fn (): int => 4, 'json', $shared));
    }

    public function testListsWithDoubleDigitKeysMatchEquivalentReorderedContexts(): void
    {
        $cache = new ViewResponseCache(new ArrayAdapter());
        $groups = \range(0, 12);
        $reordered = \array_reverse($groups, true);

        self::assertSame(1, $cache->getNormalized('sig', null, static fn (): int => 1, 'json', ['groups' => $groups]));
        self::assertSame(1, $cache->getNormalized('sig', null, static fn (): int => 2, 'json', ['groups' => $reordered]));
        self::assertSame(3, $cache->getNormalized('sig', null, static fn (): int => 3, 'json', ['groups' => \array_reverse($groups)]));
    }

    public function testNormalizedHitDoesNotProduceAgain(): void
    {
        $cache = new ViewResponseCache(new ArrayAdapter());
        $produced = 0;
        $produce = static function () use (&$produced): array {
            ++$produced;

            return ['id' => 1];
        };

        $cache->getNormalized('sig', null, $produce, 'json', ['groups' => ['a']]);
        $cache->getNormalized('sig', null, $produce, 'json', ['groups' => ['a']]);

        self::assertSame(1, $produced);
    }

    public function testNormalizedWithoutPoolAlwaysProduces(): void
    {
        $cache = new ViewResponseCache();
        $produced = 0;
        $produce = static function () use (&$produced): int {
            return ++$produced;
        };

        $cache->getNormalized('sig', null, $produce, 'json');
        $cache->getNormalized('sig', null, $produce, 'json');

        self::assertSame(2, $produced);
    }

    public function testFailedSymfonyWritesStillServePayloadAndWarnOnceWithoutPrivateData(): void
    {
        $pool = new class extends ArrayAdapter {
            public function save(CacheItemInterface $item): bool
            {
                return false;
            }
        };
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with('Failed to save a view cache entry.', []);
        $cache = new ViewResponseCache($pool, logger: $logger);

        self::assertSame('private response', $cache->get('private key', null, static fn (): string => 'private response'));
        self::assertSame([1], $cache->getNormalized('other key', null, static fn (): array => [1]));
    }

    public function testFailedRepairOfCorruptJsonEntryAlsoWarns(): void
    {
        $pool = new class extends ArrayAdapter {
            public function save(CacheItemInterface $item): bool
            {
                return false;
            }

            public function get(string $key, callable $callback, ?float $beta = null, ?array &$metadata = null): mixed
            {
                return \INF === $beta ? parent::get($key, $callback, $beta, $metadata) : 123;
            }
        };
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning');
        $cache = new ViewResponseCache($pool, logger: $logger);

        self::assertSame('{}', $cache->get('private key', null, static fn (): string => '{}'));
    }

    public function testFailedPsr6WriteStillReturnsPayloadWhenLoggerFails(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->willThrowException(new \RuntimeException('disk full'));
        $cache = new ViewResponseCache($this->createPoolExpecting(60, false), logger: $logger);

        self::assertSame([1], $cache->getNormalized('key', 60, static fn (): array => [1]));
    }

    public function testSuccessfulWriteAndHitStaySilent(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('warning');
        $cache = new ViewResponseCache(new ArrayAdapter(), logger: $logger);
        self::assertSame('ok', $cache->get('key', null, static fn (): string => 'ok'));
        self::assertSame('ok', $cache->get('key', null, static fn (): string => 'other'));
    }

    private function createPoolExpecting(int $expectedTtl, bool $saved = true): CacheItemPoolInterface
    {
        $item = $this->createMock(CacheItemInterface::class);
        $item->method('isHit')->willReturn(false);
        $item->method('set')->willReturnSelf();
        $item
            ->expects(self::once())
            ->method('expiresAfter')
            ->with($expectedTtl)
            ->willReturnSelf();

        $pool = $this->createMock(CacheItemPoolInterface::class);
        $pool->method('getItem')->willReturn($item);
        $pool->expects(self::once())->method('save')->willReturn($saved);

        return $pool;
    }
}
