<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Unit\CacheWarmer;

use ChamberOrchestra\ViewBundle\Attribute\BindsFrom;
use ChamberOrchestra\ViewBundle\CacheWarmer\BindUtilsCacheWarmer;
use ChamberOrchestra\ViewBundle\Utils\BindUtils;
use ChamberOrchestra\ViewBundle\View\BindView;
use PHPUnit\Framework\TestCase;

final class BindUtilsCacheWarmerTest extends TestCase
{
    private string $cacheDir;

    protected function setUp(): void
    {
        $this->cacheDir = \sys_get_temp_dir().'/view_bundle_test_'.\uniqid();
        \mkdir($this->cacheDir, 0o777, true);
        BindView::setBindUtils(null);
    }

    protected function tearDown(): void
    {
        BindView::setBindUtils(null);

        if (\is_dir($this->cacheDir)) {
            \array_map('unlink', \glob($this->cacheDir.'/*'));
            \rmdir($this->cacheDir);
        }
    }

    public function testWarmedGetterMappingsStayBoundedAndReadFreshValues(): void
    {
        $source = new class {
            public string $title = 'first';

            public function getTitle(): string
            {
                return 'via-'.$this->title;
            }
        };
        $target = new class {
            public ?string $title = null;
        };
        new BindUtilsCacheWarmer([$source::class, $target::class], '', 'test-build')->warmUp($this->cacheDir);
        $binder = new BindUtils('test-build', false, $this->cacheDir);
        $storage = new \ReflectionProperty($binder, 'storage');
        $limit = new \ReflectionClass($binder)->getConstant('MAX_CACHE_SIZE');
        $storage->setValue($binder, \array_fill(0, $limit, []));

        $binder->sync($target, $source);
        self::assertSame('via-first', $target->title);
        $source->title = 'second';
        $target->title = null;
        $binder->sync($target, $source);
        self::assertSame('via-second', $target->title);
        self::assertCount($limit, $storage->getValue($binder));
    }

    public function testWarmBindingRecoversInheritedPrivateFieldsFromTheirDeclaringClass(): void
    {
        $source = new class extends PrivateSource {
            public int $other = 8;
        };
        $target = new class {
            public ?int $number = null;
            public ?int $other = null;
        };
        new BindUtilsCacheWarmer([$target::class, $source::class], '', 'private')->warmUp($this->cacheDir);

        new BindUtils('private', false, $this->cacheDir)->sync($target, $source);
        self::assertSame(27, $target->number);
        self::assertSame(8, $target->other);
    }

    public function testCachedFieldMetadataKeepsPairDirectionAndIgnoresUntypedFields(): void
    {
        $named = new class {
            public string $title = '';
            public $ignored;
        };
        $union = new class {
            public string|int $title = 0;
            public string $ignored = '';
        };
        $file = new BindUtilsCacheWarmer([$named::class, $union::class])->warmUp($this->cacheDir)[0];

        $map = require $file;
        self::assertSame(['title'], \array_keys($map[$named::class.'@'.$union::class]));
        self::assertSame([], $map[$union::class.'@'.$named::class]);
        self::assertSame(['ignored'], \array_keys($map[$union::class.'@'.$union::class]));
    }

    public function testDuplicateSourcesAndTargetsAreExportedOnlyOnce(): void
    {
        $target = new #[BindsFrom(CacheWarmerSourceEntity::class)] #[BindsFrom(CacheWarmerSourceEntity::class)] class {
            public string $name;
        };
        $file = new BindUtilsCacheWarmer([$target::class, $target::class])->warmUp($this->cacheDir)[0];
        $key = $target::class.'@'.CacheWarmerSourceEntity::class;

        self::assertSame(1, \substr_count(\file_get_contents($file), \var_export($key, true)));
        self::assertSame([$key], \array_keys(require $file));
    }

    public function testWarmupPreservesLiteralClassKeysAndDeclaringClasses(): void
    {
        $view = new class extends CacheWarmerSourceEntity {
            public int $count = 0;
        };
        $class = $view::class;
        $classes = [$class, $class];
        $files = new BindUtilsCacheWarmer($classes, '', 'test-build')->warmUp($this->cacheDir);
        $cached = require $files[0];

        self::assertSame([$class.'@'.$class], \array_keys($cached));
        self::assertSame([
            'count' => \array_fill(0, 2, ['class' => $class, 'name' => 'count']),
            'name' => \array_fill(0, 2, ['class' => CacheWarmerSourceEntity::class, 'name' => 'name']),
        ], $cached[$class.'@'.$class]);
    }

    public function testIsOptional(): void
    {
        $warmer = new BindUtilsCacheWarmer([], '', 'test-build');
        self::assertTrue($warmer->isOptional());
    }

    public function testWarmUpGeneratesCacheFile(): void
    {
        $testView = new class((object) []) extends BindView {
            public string $name = '';
            public int $age = 0;
        };

        $viewClasses = [$testView::class];
        $warmer = new BindUtilsCacheWarmer($viewClasses, '', 'test-build');

        $files = $warmer->warmUp($this->cacheDir);

        self::assertCount(1, $files);
        self::assertSame($this->cacheDir.'/bind_utils_mappings_test-build.php', $files[0]);
        self::assertFileExists($files[0]);
    }

    public function testGeneratedCacheContainsPropertyMappings(): void
    {
        $testView1 = new class((object) []) extends BindView {
            public string $name = '';
            public int $id = 0;
        };

        $testView2 = new class((object) []) extends BindView {
            public string $name = '';
            public string $email = '';
        };

        $viewClasses = [$testView1::class, $testView2::class];
        $warmer = new BindUtilsCacheWarmer($viewClasses, '', 'test-build');

        $files = $warmer->warmUp($this->cacheDir);
        $cached = require $files[0];

        self::assertIsArray($cached);

        // Should have mappings for View1->View2
        $key = $testView1::class.'@'.$testView2::class;
        self::assertArrayHasKey($key, $cached);

        $mapping = $cached[$key];
        self::assertIsArray($mapping);

        // Both views have 'name' property - should be mapped
        self::assertArrayHasKey('name', $mapping);
        self::assertIsArray($mapping['name']);
        self::assertCount(2, $mapping['name']); // [targetData, sourceData]

        // 'id' and 'email' are not common - should not be mapped
        self::assertArrayNotHasKey('id', $mapping);
        self::assertArrayNotHasKey('email', $mapping);
    }

    public function testHandlesEmptyViewClasses(): void
    {
        $warmer = new BindUtilsCacheWarmer([], '', 'test-build');

        $files = $warmer->warmUp($this->cacheDir);

        self::assertCount(1, $files);
        self::assertFileExists($files[0]);

        $cached = require $files[0];
        self::assertSame([], $cached);
    }

    public function testPrecomputesAllViewToViewCombinations(): void
    {
        $view1 = new class((object) []) extends BindView {
            public string $shared = '';
        };

        $view2 = new class((object) []) extends BindView {
            public string $shared = '';
        };

        $view3 = new class((object) []) extends BindView {
            public string $shared = '';
        };

        $viewClasses = [$view1::class, $view2::class, $view3::class];
        $warmer = new BindUtilsCacheWarmer($viewClasses, '', 'test-build');

        $files = $warmer->warmUp($this->cacheDir);
        $cached = require $files[0];

        // Should have 3x3 = 9 mappings (including self-mappings)
        self::assertCount(9, $cached);

        // Check all combinations exist
        foreach ($viewClasses as $target) {
            foreach ($viewClasses as $source) {
                $key = $target.'@'.$source;
                self::assertArrayHasKey($key, $cached, "Missing mapping for $key");
            }
        }
    }

    public function testWarmUpUsesBindsFromAttributeWhenPresent(): void
    {
        $viewClasses = [CacheWarmerAnnotatedView::class, CacheWarmerUnannotatedView::class];
        $warmer = new BindUtilsCacheWarmer($viewClasses, '', 'test-build');

        $files = $warmer->warmUp($this->cacheDir);
        $cached = require $files[0];

        // Annotated view should only have mapping from declared source
        $annotatedFromSource = CacheWarmerAnnotatedView::class.'@'.CacheWarmerSourceEntity::class;
        self::assertArrayHasKey($annotatedFromSource, $cached);

        // Annotated view should NOT have mapping from unannotated view (not in BindsFrom)
        $annotatedFromUnannotated = CacheWarmerAnnotatedView::class.'@'.CacheWarmerUnannotatedView::class;
        self::assertArrayNotHasKey($annotatedFromUnannotated, $cached);
    }

    public function testDeclaredModeOnlyWarmsExplicitSources(): void
    {
        $warmer = new BindUtilsCacheWarmer(
            [CacheWarmerAnnotatedView::class, CacheWarmerUnannotatedView::class],
            '',
            'test-build',
            'declared',
        );

        $files = $warmer->warmUp($this->cacheDir);
        $cached = require $files[0];

        self::assertSame([CacheWarmerAnnotatedView::class.'@'.CacheWarmerSourceEntity::class], \array_keys($cached));
    }

    public function testDeclaredModeWithNoAttributesWritesAnEmptyCache(): void
    {
        $warmer = new BindUtilsCacheWarmer([CacheWarmerUnannotatedView::class], '', 'test-build', 'declared');

        $files = $warmer->warmUp($this->cacheDir);

        self::assertSame([], require $files[0]);
    }

    public function testUnknownWarmupModeIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new BindUtilsCacheWarmer([], '', 'test-build', 'invalid');
    }

    public function testMixedAnnotatedAndUnannotatedViews(): void
    {
        $viewClasses = [CacheWarmerAnnotatedView::class, CacheWarmerUnannotatedView::class];
        $warmer = new BindUtilsCacheWarmer($viewClasses, '', 'test-build');

        $files = $warmer->warmUp($this->cacheDir);
        $cached = require $files[0];

        // Unannotated view should have mappings from ALL view classes (N² fallback)
        $unannotatedFromAnnotated = CacheWarmerUnannotatedView::class.'@'.CacheWarmerAnnotatedView::class;
        $unannotatedFromUnannotated = CacheWarmerUnannotatedView::class.'@'.CacheWarmerUnannotatedView::class;
        self::assertArrayHasKey($unannotatedFromAnnotated, $cached);
        self::assertArrayHasKey($unannotatedFromUnannotated, $cached);

        // Annotated view should only map from its declared source
        $annotatedFromSource = CacheWarmerAnnotatedView::class.'@'.CacheWarmerSourceEntity::class;
        self::assertArrayHasKey($annotatedFromSource, $cached);

        // Count: annotated=1 (from source entity) + unannotated=2 (from all views)
        self::assertCount(3, $cached);
    }
}

class CacheWarmerSourceEntity
{
    public string $name = '';
}

#[BindsFrom(CacheWarmerSourceEntity::class)]
class CacheWarmerAnnotatedView extends BindView
{
    public string $name = '';

    public function __construct(object $object)
    {
        parent::__construct($object);
    }
}

class CacheWarmerUnannotatedView extends BindView
{
    public string $name = '';

    public function __construct(object $object)
    {
        parent::__construct($object);
    }
}

class PrivateSource
{
    private int $number = 27;
}
