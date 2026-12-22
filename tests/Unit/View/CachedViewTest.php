<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Unit\View;

use ChamberOrchestra\ViewBundle\View\CachedView;
use ChamberOrchestra\ViewBundle\View\SourceCacheSignatureInterface;
use ChamberOrchestra\ViewBundle\View\View;
use ChamberOrchestra\ViewBundle\View\ViewInterface;
use PHPUnit\Framework\TestCase;

final class CachedViewTest extends TestCase
{
    public function testDefaultDescriptorDoesNotAllocateACapturingFactory(): void
    {
        $descriptor = new CachedView(new CachedViewSourceEntity(5, 'Alice'), SignedUserView::class);
        self::assertFalse(\array_any((array) $descriptor, static fn (mixed $v): bool => $v instanceof \Closure));
        self::assertNotSame($descriptor->createView(), $descriptor->createView());
    }

    public function testDescriptorCannotBeSerializedWithItsRawSource(): void
    {
        $descriptor = new CachedView(new CachedViewSourceEntity(5, 'Alice'), SignedUserView::class);
        $this->expectException(\Exception::class);
        \serialize($descriptor);
    }

    public function testDescriptorCannotBeHydratedOutsideItsConstructor(): void
    {
        $this->expectException(\LogicException::class);
        new \ReflectionClass(CachedView::class)->newInstanceWithoutConstructor()->__unserialize([]);
    }

    public function testInvokableFactoryStillReceivesNoArguments(): void
    {
        $factory = new class {
            public function __invoke(): ViewInterface
            {
                TestCase::assertSame(0, \func_num_args());

                return new PlainSignatureLessView();
            }
        };
        $descriptor = new CachedView(new CachedViewSourceEntity(5, 'Alice'), SignedUserView::class, $factory);
        self::assertInstanceOf(PlainSignatureLessView::class, $descriptor->createView());
    }

    public function testSignatureIsComputedFromTheSourceWithoutBuildingTheView(): void
    {
        $source = new CachedViewSourceEntity(7, 'Alice');
        $view = new CachedView($source, SignedUserView::class);

        self::assertSame($view->getCacheSignature(), new CachedView($source, SignedUserView::class)->getCacheSignature());
        self::assertNotSame($view->getCacheSignature(), new CachedView(new CachedViewSourceEntity(8, 'Alice'), SignedUserView::class)->getCacheSignature());
        self::assertSame(0, SignedUserView::$constructed, 'The view must not be built to compute the signature');
    }

    public function testBinarySignatureDoesNotThrow(): void
    {
        $source = new CachedViewSourceEntity(7, 'Alice');

        $a = new CachedView($source, BinarySignatureView::class, variation: "\xff\xfe")->getCacheSignature();
        $b = new CachedView($source, BinarySignatureView::class, variation: "\xff\xfd")->getCacheSignature();

        self::assertNotSame($a, $b);
    }

    public function testViewClassesWithTheSameSourceSignatureDoNotShareAnEntry(): void
    {
        $source = new CachedViewSourceEntity(7, 'Alice');

        self::assertNotSame(
            new CachedView($source, SignedUserView::class)->getCacheSignature(),
            new CachedView($source, SameSignatureOtherView::class)->getCacheSignature(),
        );
    }

    public function testExplicitVariationChangesTheSignature(): void
    {
        $source = new CachedViewSourceEntity(7, 'Alice');

        $plain = new CachedView($source, SignedUserView::class)->getCacheSignature();
        $tenantA = new CachedView($source, SignedUserView::class, variation: 'tenant:a')->getCacheSignature();
        $tenantB = new CachedView($source, SignedUserView::class, variation: 'tenant:b')->getCacheSignature();

        self::assertCount(3, \array_unique([$plain, $tenantA, $tenantB]));
    }

    public function testDefaultFactoryBuildsTheViewClassFromTheSource(): void
    {
        $source = new CachedViewSourceEntity(7, 'Alice');
        $view = new CachedView($source, SignedUserView::class);

        $created = $view->createView();

        self::assertInstanceOf(SignedUserView::class, $created);
        self::assertSame($source, $created->source);
    }

    public function testExplicitFactoryOverridesTheDefault(): void
    {
        $inner = new class extends View {
        };

        $view = new CachedView(
            new CachedViewSourceEntity(7, 'Alice'),
            SignedUserView::class,
            static fn (): ViewInterface => $inner,
        );

        self::assertSame($inner, $view->createView());
    }

    public function testTtlDefaultsToNull(): void
    {
        $view = new CachedView(new CachedViewSourceEntity(7, 'Alice'), SignedUserView::class);

        self::assertNull($view->getTtl());

        $view = new CachedView(new CachedViewSourceEntity(7, 'Alice'), SignedUserView::class, ttl: 300);

        self::assertSame(300, $view->getTtl());
    }

    public function testRejectsViewClassWithoutSourceSignature(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('must implement');

        new CachedView(new CachedViewSourceEntity(7, 'Alice'), PlainSignatureLessView::class);
    }

    protected function setUp(): void
    {
        SignedUserView::$constructed = 0;
    }
}

final class CachedViewSourceEntity
{
    public function __construct(
        public int $id,
        public string $name,
    ) {
    }
}

final class SignedUserView extends View implements SourceCacheSignatureInterface
{
    public static int $constructed = 0;

    public function __construct(public object $source)
    {
        ++self::$constructed;
    }

    public static function createCacheSignature(object $source): string
    {
        \assert($source instanceof CachedViewSourceEntity);

        return 'user_'.$source->id;
    }
}

final class PlainSignatureLessView extends View
{
}

final class SameSignatureOtherView extends View implements SourceCacheSignatureInterface
{
    public static function createCacheSignature(object $source): string
    {
        \assert($source instanceof CachedViewSourceEntity);

        return 'user_'.$source->id;
    }
}

final class BinarySignatureView extends View implements SourceCacheSignatureInterface
{
    public static function createCacheSignature(object $source): string
    {
        return \hash('sha256', 'x', true);
    }
}
