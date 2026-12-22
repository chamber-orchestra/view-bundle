<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Unit\View;

use ChamberOrchestra\ViewBundle\View\IterableView;
use ChamberOrchestra\ViewBundle\View\View;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

final class IterableViewTest extends TestCase
{
    public function testClassStringKeepsObjectOnlyContractWithPermissiveConstructor(): void
    {
        $this->expectException(\TypeError::class);
        new IterableView([42], NoArgumentsView::class);
    }

    public function testOverriddenMapUsesLateStaticBindingAndKeepsRepeatedKeys(): void
    {
        $entries = (static function (): \Generator {
            yield 'same' => ['id' => 1];
            yield 'same' => ['id' => 2];
        })();
        $list = new class($entries) extends IterableView {
            protected static function map(array|object $value): DummyChildView
            {
                return new DummyChildView((object) $value);
            }
        };

        self::assertSame([1, 2], \array_map(static fn ($item) => $item->source->id, $list->entries));
    }

    public function testItMapsEntriesWithCallable(): void
    {
        $view = new IterableView([1, 2], static fn (int $value) => $value * 10);

        self::assertSame([10, 20], $view->entries);
    }

    public function testItMapsEntriesWithClassString(): void
    {
        $items = [(object) ['id' => 1], (object) ['id' => 2]];
        $view = new IterableView($items, DummyChildView::class);

        self::assertCount(2, $view->entries);
        self::assertInstanceOf(DummyChildView::class, $view->entries[0]);
        self::assertSame($items[0], $view->entries[0]->source);
    }

    public function testItThrowsWhenNoMapProvided(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('should be defined or mapping closure should be passed');

        new IterableView([new \stdClass()]);
    }

    public function testItThrowsWhenClassStringDoesNotExist(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Mapping class');

        new IterableView([new \stdClass()], 'MissingViewClass');
    }

    public function testItThrowsWhenClassStringDoesNotImplementViewInterface(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('must implement ViewInterface');

        new IterableView([new \stdClass()], \stdClass::class);
    }

    public function testGeneratorWithRepeatedKeysKeepsEveryEntry(): void
    {
        $generator = (static function (): \Generator {
            yield 'k' => 1;
            yield 'k' => 2;
            yield 'k' => 3;
        })();

        $view = new IterableView($generator, static fn (int $v): int => $v * 10);

        self::assertSame([10, 20, 30], $view->entries);
    }

    public function testNonListArrayBecomesAList(): void
    {
        $view = new IterableView(['a' => 1, 'b' => 2], static fn (int $v): int => $v);

        self::assertSame([1, 2], $view->entries);
    }

    public function testNormalizePassesFormatAndContextToEntries(): void
    {
        $view = new IterableView([1], static fn (int $v): int => $v);

        $normalizer = $this->createMock(NormalizerInterface::class);
        $normalizer
            ->expects(self::once())
            ->method('normalize')
            ->with([1], 'json', ['groups' => ['public']])
            ->willReturn(['ok']);

        self::assertSame(['ok'], $view->normalize($normalizer, 'json', ['groups' => ['public']]));
    }

    public function testNormalizeDelegatesEntries(): void
    {
        $view = new IterableView([1, 2], static fn (int $v) => $v + 1);

        $normalizer = $this->createMock(NormalizerInterface::class);
        $normalizer
            ->expects(self::once())
            ->method('normalize')
            ->with([2, 3])
            ->willReturn(['ok']);

        $result = $view->normalize($normalizer);

        self::assertSame(['ok'], $result);
    }
}

final class DummyChildView extends View
{
    public function __construct(public object $source)
    {
    }
}

final class NoArgumentsView extends View
{
}
