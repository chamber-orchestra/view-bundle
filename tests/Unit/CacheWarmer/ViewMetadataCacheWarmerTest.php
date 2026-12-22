<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Unit\CacheWarmer;

use ChamberOrchestra\ViewBundle\CacheWarmer\ViewMetadataCacheWarmer;
use ChamberOrchestra\ViewBundle\Serializer\Metadata\ViewMetadataFactory;
use ChamberOrchestra\ViewBundle\View\CacheableViewInterface;
use ChamberOrchestra\ViewBundle\View\NativeScalarViewInterface;
use ChamberOrchestra\ViewBundle\View\View;
use PHPUnit\Framework\TestCase;

final class ViewMetadataCacheWarmerTest extends TestCase
{
    private string $cacheDir;

    protected function setUp(): void
    {
        $this->cacheDir = \sys_get_temp_dir().'/view_bundle_test_'.\uniqid();
        \mkdir($this->cacheDir, 0o777, true);
    }

    protected function tearDown(): void
    {
        if (\is_dir($this->cacheDir)) {
            \array_map('unlink', \glob($this->cacheDir.'/*'));
            \rmdir($this->cacheDir);
        }
    }

    public function testWarmUpPreservesNullableAndDefaultFlagsAndAnonymousClassName(): void
    {
        $view = new class extends View {
            public ?string $caption;
            public int $count = 0;
            public static string $ignored = '';
        };
        $warmer = new ViewMetadataCacheWarmer(new ViewMetadataFactory(), [$view::class, $view::class]);
        $path = $warmer->warmUp($this->cacheDir)[0];
        self::assertSame([$view::class => [
            'className' => $view::class,
            'properties' => [
                ['name' => 'caption', 'nullable' => true, 'hasDefaultValue' => false],
                ['name' => 'count', 'nullable' => false, 'hasDefaultValue' => true],
            ],
        ]], require $path);
    }

    public function testProjectionPreservesFieldOrderAndOnlyIncludesEligibleChildren(): void
    {
        $view = new class implements NativeScalarViewInterface {
            public string $name;
            public ?ProjectionChild $child = null;
            public ?CachedProjectionChild $cached = null;
            public ?UnknownProjectionChild $unknown = null;
            public View $ordinary;
            public ProjectionChild|string $union;
            public static int $skip;
            private ProjectionChild $hidden;
        };
        $cold = new ViewMetadataFactory();
        $warmer = new ViewMetadataCacheWarmer($cold, [$view::class], '', 'projection');
        $autoloads = [];
        $spy = static function (string $class) use (&$autoloads): void {
            if (UnknownProjectionChild::class === $class) {
                $autoloads[] = $class;
            }
        };
        \spl_autoload_register($spy, true, true);
        try {
            $warmer->warmUp($this->cacheDir);
            $warm = new ViewMetadataFactory($this->cacheDir, 'projection');
            foreach ([$cold, $warm] as $factory) {
                self::assertSame(['name', 'child', 'cached', 'unknown', 'ordinary', 'union'], $factory->getProjectionFields($view::class));
                self::assertSame(['child' => ProjectionChild::class], $factory->getProjectionChildren($view::class));
            }
            self::assertSame([], new \ReflectionProperty($warm, 'cache')->getValue($warm));
            self::assertSame([], $autoloads);
        } finally {
            \spl_autoload_unregister($spy);
        }
    }

    public function testColdProjectionDoesNotHydrateFullMetadataAndPreservesItsFieldList(): void
    {
        $view = new class implements NativeScalarViewInterface {
            public int $age;
            public ?ProjectionChild $child = null;
            public static string $shared;
            private string $private;
        };
        $factory = new ViewMetadataFactory();
        $fields = $factory->getProjectionFields($view::class);
        self::assertSame(['child' => ProjectionChild::class], $factory->getProjectionChildren($view::class));
        self::assertSame([], new \ReflectionProperty($factory, 'cache')->getValue($factory));
        self::assertSame(\array_column($factory->getMetadata($view::class)->properties, 'name'), $fields);
    }

    public function testLegacyCacheUsesItsOwnAllowlistWithoutAutoloadingTheView(): void
    {
        $legacy = [MissingView::class => ['className' => MissingView::class, 'properties' => [['name' => 'only', 'nullable' => true, 'hasDefaultValue' => true]]]];
        \file_put_contents($this->cacheDir.'/view_metadata_legacy.php', '<?php return '.\var_export($legacy, true).';');
        $factory = new ViewMetadataFactory($this->cacheDir, 'legacy');
        self::assertSame(['only'], $factory->getProjectionFields(MissingView::class));
        self::assertSame([], $factory->getProjectionChildren(MissingView::class));
    }

    public function testIsNotOptional(): void
    {
        $warmer = new ViewMetadataCacheWarmer(new ViewMetadataFactory(), [], '', 'test-build');
        self::assertFalse($warmer->isOptional());
    }

    public function testWarmUpGeneratesCacheFile(): void
    {
        $testViewClass = new class extends View {
            public string $foo = 'bar';
            public ?int $nullable = null;
        };

        $viewClasses = [$testViewClass::class];
        $factory = new ViewMetadataFactory();
        $warmer = new ViewMetadataCacheWarmer($factory, $viewClasses, '', 'test-build');

        $files = $warmer->warmUp($this->cacheDir);

        self::assertCount(1, $files);
        self::assertSame($this->cacheDir.'/view_metadata_test-build.php', $files[0]);
        self::assertFileExists($files[0]);
    }

    public function testGeneratedCacheContainsCorrectMetadata(): void
    {
        $testViewClass = new class extends View {
            public string $name = 'test';
            public ?string $optional = null;
            public int $count = 0;
        };

        $viewClasses = [$testViewClass::class];
        $factory = new ViewMetadataFactory();
        $warmer = new ViewMetadataCacheWarmer($factory, $viewClasses, '', 'test-build');

        $files = $warmer->warmUp($this->cacheDir);
        $cached = require $files[0];

        self::assertIsArray($cached);
        self::assertArrayHasKey($testViewClass::class, $cached);

        $metadata = $cached[$testViewClass::class];
        self::assertArrayHasKey('className', $metadata);
        self::assertArrayHasKey('properties', $metadata);
        self::assertSame($testViewClass::class, $metadata['className']);

        // Check properties
        $properties = $metadata['properties'];
        self::assertCount(3, $properties);

        $propNames = \array_column($properties, 'name');
        self::assertContains('name', $propNames);
        self::assertContains('optional', $propNames);
        self::assertContains('count', $propNames);

        // Check nullable flags
        foreach ($properties as $prop) {
            if ('optional' === $prop['name']) {
                self::assertTrue($prop['nullable']);
            } elseif ('name' === $prop['name'] || 'count' === $prop['name']) {
                self::assertFalse($prop['nullable']);
            }
        }
    }

    public function testHandlesEmptyViewClasses(): void
    {
        $factory = new ViewMetadataFactory();
        $warmer = new ViewMetadataCacheWarmer($factory, [], '', 'test-build');

        $files = $warmer->warmUp($this->cacheDir);

        self::assertCount(1, $files);
        self::assertFileExists($files[0]);

        $cached = require $files[0];
        self::assertSame([], $cached);
    }

    public function testHandlesMultipleViewClasses(): void
    {
        $view1 = new class extends View {
            public string $prop1 = 'a';
        };

        $view2 = new class extends View {
            public int $prop2 = 1;
        };

        $viewClasses = [$view1::class, $view2::class];
        $factory = new ViewMetadataFactory();
        $warmer = new ViewMetadataCacheWarmer($factory, $viewClasses, '', 'test-build');

        $files = $warmer->warmUp($this->cacheDir);
        $cached = require $files[0];

        self::assertCount(2, $cached);
        self::assertArrayHasKey($view1::class, $cached);
        self::assertArrayHasKey($view2::class, $cached);
    }
}

final class ProjectionChild implements NativeScalarViewInterface
{
    public string $name;
}

final class CachedProjectionChild implements NativeScalarViewInterface, CacheableViewInterface
{
    public function getCacheSignature(): string
    {
        return 'cached';
    }
}
