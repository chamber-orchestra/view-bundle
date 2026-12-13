<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Unit\View;

use ChamberOrchestra\ViewBundle\Attribute\Type;
use ChamberOrchestra\ViewBundle\Cache\ViewResponseCache;
use ChamberOrchestra\ViewBundle\Serializer\Metadata\ViewMetadataFactory;
use ChamberOrchestra\ViewBundle\Serializer\Normalizer\ViewNormalizer;
use ChamberOrchestra\ViewBundle\View\BindView;
use ChamberOrchestra\ViewBundle\View\CachedBindView;
use ChamberOrchestra\ViewBundle\View\IterableView;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;

final class CachedBindViewTest extends TestCase
{
    protected function setUp(): void
    {
        BindView::setBindUtils(null);
    }

    protected function tearDown(): void
    {
        BindView::setBindUtils(null);
    }

    public function testConstructionDoesNotBind(): void
    {
        $source = new CachedBindSourceEntity();
        $view = new CachedBindUserView($source);

        self::assertSame(0, $source->getterCalls, 'The source must not be read before bind()');
        self::assertNull($view->name);
    }

    public function testCacheSignatureIsAvailableBeforeBinding(): void
    {
        $source = new CachedBindSourceEntity();
        $view = new CachedBindUserView($source);

        self::assertSame(\json_encode(['bind', CachedBindUserView::class, \bin2hex('user_7')], \JSON_UNESCAPED_SLASHES), $view->getCacheSignature());
        self::assertNull($view->name, 'Computing the signature must not trigger binding');
    }

    public function testViewClassesSharingASignatureGetDistinctCacheSignatures(): void
    {
        $source = new CachedBindSourceEntity();

        self::assertNotSame(
            new CachedBindFullView($source)->getCacheSignature(),
            new CachedBindSmallView($source)->getCacheSignature(),
        );
    }

    public function testBindSyncsOnceAndIsIdempotent(): void
    {
        $source = new CachedBindSourceEntity();
        $view = new CachedBindUserView($source);

        $view->bind();

        self::assertSame('Alice', $view->name);
        self::assertSame(1, $source->getterCalls);

        $view->bind();

        self::assertSame(1, $source->getterCalls, 'Repeated bind() calls must not re-sync');
    }

    public function testNormalizationTriggersBinding(): void
    {
        $serializer = new Serializer(
            [new ViewNormalizer(new ViewMetadataFactory()), new ObjectNormalizer()],
            [new JsonEncoder()],
        );

        $view = new CachedBindUserView(new CachedBindSourceEntity());

        self::assertSame('{"name":"Alice"}', $serializer->serialize($view, 'json'));
    }

    public function testListVersionKeyBuildsAndSerializesOnlyOnAMiss(): void
    {
        $serializer = new Serializer(
            [new ViewNormalizer(new ViewMetadataFactory()), new ObjectNormalizer()],
            [new JsonEncoder()],
        );
        $cache = new ViewResponseCache(new ArrayAdapter());
        $entities = [new CachedBindListEntity('a'), new CachedBindListEntity('b'), new CachedBindListEntity('c')];
        $serializations = 0;
        $request = static function (CachedBindListContainer $container) use ($serializer, $cache, &$serializations): string {
            $view = new CachedBindListView($container);

            return $cache->get($view->getCacheSignature(), null, static function () use ($serializer, $view, &$serializations): string {
                ++$serializations;

                return $serializer->serialize($view, 'json');
            });
        };
        $z = new CachedBindListEntity('z');
        $builds = static fn (): int => \array_sum(\array_map(static fn (CachedBindListEntity $e): int => $e->getterCalls, [...$entities, $z]));

        $cold = $request(new CachedBindListContainer($entities, 1));
        self::assertSame('{"items":{"entries":[{"name":"a"},{"name":"b"},{"name":"c"}]}}', $cold);
        self::assertSame([1, 3], [$serializations, $builds()], 'A miss serializes once and binds every element once');

        for ($i = 0; $i < 5; ++$i) {
            self::assertSame($cold, $request(new CachedBindListContainer($entities, 1)));
        }
        self::assertSame([1, 3], [$serializations, $builds()], 'Hits must neither serialize nor bind any element');

        // membership, order and element changes all move the version: the entry is rebuilt
        $changed = [$entities[2], $entities[0], $z];
        $refreshed = $request(new CachedBindListContainer($changed, 2));
        self::assertSame('{"items":{"entries":[{"name":"c"},{"name":"a"},{"name":"z"}]}}', $refreshed);
        self::assertSame(2, $serializations);
        // the previous version stays addressable and unchanged
        self::assertSame($cold, $request(new CachedBindListContainer($entities, 1)));
        self::assertSame(2, $serializations);
    }
}

final class CachedBindListEntity
{
    public int $getterCalls = 0;

    public function __construct(private readonly string $name)
    {
    }

    public function getName(): string
    {
        ++$this->getterCalls;

        return $this->name;
    }
}

final class CachedBindListItemView extends BindView
{
    public ?string $name = null;
}

final readonly class CachedBindListContainer
{
    /**
     * @param list<CachedBindListEntity> $items
     */
    public function __construct(public array $items, public int $version)
    {
    }
}

final class CachedBindListView extends CachedBindView
{
    #[Type(CachedBindListItemView::class)]
    public ?IterableView $items = null;

    public static function createCacheSignature(object $source): string
    {
        \assert($source instanceof CachedBindListContainer);

        return 'list_'.$source->version;
    }
}

final class CachedBindSourceEntity
{
    public int $getterCalls = 0;

    private string $name = 'Alice';

    public function getId(): int
    {
        return 7;
    }

    public function getName(): string
    {
        ++$this->getterCalls;

        return $this->name;
    }
}

final class CachedBindUserView extends CachedBindView
{
    public ?string $name = null;

    public static function createCacheSignature(object $source): string
    {
        \assert($source instanceof CachedBindSourceEntity);

        return 'user_'.$source->getId();
    }
}

abstract class CachedBindSharedSignatureView extends CachedBindView
{
    public static function createCacheSignature(object $source): string
    {
        \assert($source instanceof CachedBindSourceEntity);

        return 'shared_'.$source->getId();
    }
}

final class CachedBindFullView extends CachedBindSharedSignatureView
{
}

final class CachedBindSmallView extends CachedBindSharedSignatureView
{
}
