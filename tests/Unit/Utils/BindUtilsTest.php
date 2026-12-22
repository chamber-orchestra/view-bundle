<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Unit\Utils;

use ChamberOrchestra\ViewBundle\Attribute\Type;
use ChamberOrchestra\ViewBundle\Utils\BindUtils;
use ChamberOrchestra\ViewBundle\View\BindView;
use ChamberOrchestra\ViewBundle\View\IterableView;
use PHPUnit\Framework\TestCase;

final class BindUtilsTest extends TestCase
{
    protected function setUp(): void
    {
        BindView::setBindUtils(null);
    }

    protected function tearDown(): void
    {
        BindView::setBindUtils(null);
    }

    public function testMixedTargetVisibilityKeepsSetterAndPopulatedChecksAcrossRows(): void
    {
        $template = new class {
            public ?int $id = null;
            private ?string $label = null;
            public int $writes = 0;

            public function setLabel(string $label): void
            {
                ++$this->writes;
                $this->label = \strtoupper($label);
            }

            public function getLabel(): ?string
            {
                return $this->label;
            }
        };
        $source = new class {
            public int $id = 1;
            public string $label = 'first';
        };
        $binder = new BindUtils();
        foreach (['first', 'second'] as $i => $label) {
            $target = clone $template;
            $source->id = $i;
            $source->label = $label;
            $binder->sync($target, $source);
            $source->id = 42;
            $source->label = 'ignored';
            $binder->sync($target, $source);
            self::assertSame([$i, \strtoupper($label), 1], [$target->id, $target->getLabel(), $target->writes]);
        }
    }

    public function testCompatibilityOfNamedUnionAndIntersectionSources(): void
    {
        $fixture = new class {
            public int $value;
            public int|\DateTimeImmutable $mixed;
            public \Iterator&\Countable $intersection;
            public (\Iterator&\Countable)|\DateTimeInterface $objects;
            public \DateTimeImmutable $date;
            public IterableView $list;
        };
        $type = static fn (string $name) => new \ReflectionProperty($fixture, $name)->getType();

        self::assertTrue(BindUtils::isReflectionTypeValidForInitialization($type('value'), $type('mixed')));
        self::assertFalse(BindUtils::isReflectionTypeValidForInitialization($type('value'), $type('objects')));
        self::assertTrue(BindUtils::isReflectionTypeValidForInitialization($type('date'), $type('objects')));
        self::assertFalse(BindUtils::isReflectionTypeValidForInitialization($type('date'), $type('intersection')));
        self::assertTrue(BindUtils::isReflectionTypeValidForInitialization($type('list'), $type('intersection')));
        self::assertFalse(BindUtils::isReflectionTypeValidForInitialization($type('mixed'), $type('value')));
    }

    public function testBuiltinAutoConfigurationSkipsAutoloaders(): void
    {
        $fixture = new class {
            public int $count;
        };
        $type = new \ReflectionProperty($fixture, 'count')->getType();
        $requests = [];
        $spy = static function (string $name) use (&$requests): void {
            if ('int' === $name) {
                $requests[] = $name;
            }
        };
        \spl_autoload_register($spy, true, true);
        try {
            self::assertFalse(BindUtils::isAutoConfigurableType($type));
        } finally {
            \spl_autoload_unregister($spy);
        }

        self::assertSame([], $requests);
    }

    public function testRepeatedBindingReadsFreshValuesWithoutReflectingTheirTypeAgain(): void
    {
        $source = new class {
            public string $name = 'first';
        };
        $target = new class {
            public ?string $name = null;
        };
        $property = new class($target, 'name') extends \ReflectionProperty {
            public int $reads = 0;

            public function getType(): ?\ReflectionType
            {
                ++$this->reads;

                return parent::getType();
            }
        };
        $binder = new BindUtils();
        $reflection = new \ReflectionProperty($binder, 'reflectionService')->getValue($binder);
        new \ReflectionProperty($reflection, 'storage')->setValue($reflection, [$target::class => ['name' => $property]]);

        $binder->sync($target, $source);
        self::assertSame('first', $target->name);
        $reads = $property->reads;
        self::assertGreaterThan(0, $reads);

        $target->name = null;
        $source->name = 'second';
        $binder->sync($target, $source);
        self::assertSame('second', $target->name);
        self::assertSame($reads, $property->reads);
    }

    public function testIterableMapperReadsTypeAttributeOnceWithoutRetainingEntries(): void
    {
        $source = new class {
            public array $items = [];
        };
        $target = new class {
            #[Type(ChildView::class)]
            public ?IterableView $items = null;
        };
        $property = new class($target, 'items') extends \ReflectionProperty {
            public int $reads = 0;

            public function getAttributes(?string $name = null, int $flags = 0): array
            {
                ++$this->reads;

                return parent::getAttributes($name, $flags);
            }
        };
        $binder = new BindUtils();
        $reflection = new \ReflectionProperty($binder, 'reflectionService')->getValue($binder);
        new \ReflectionProperty($reflection, 'storage')->setValue($reflection, [$target::class => ['items' => $property]]);

        $source->items = [new \stdClass()];
        $reference = \WeakReference::create($source->items[0]);
        $binder->sync($target, $source);
        self::assertSame($source->items[0], $target->items->entries[0]->source);
        $target->items = null;
        $source->items = [new \stdClass()];
        $binder->sync($target, $source);
        self::assertSame($source->items[0], $target->items->entries[0]->source);
        self::assertNull($reference->get());
        self::assertSame(1, $property->reads);
    }

    public function testBuiltinTypesNeverReachTheClassAutoloader(): void
    {
        $source = new class {
            public string $name = 'Alice';
            public int $age = 30;
        };
        $target = new class {
            public ?string $name = null;
            public int $age;
        };
        $requests = [];
        $spy = static function (string $class) use (&$requests): void {
            if (\in_array($class, ['string', 'int'], true)) {
                $requests[] = $class;
            }
        };

        $binder = new BindUtils();
        \spl_autoload_register($spy, true, true);
        try {
            $binder->sync($target, $source);
        } finally {
            \spl_autoload_unregister($spy);
        }
        self::assertSame('Alice', $target->name);
        self::assertSame(30, $target->age);
        self::assertSame([], $requests);
    }

    public function testConstructorAcceptsConfigParameters(): void
    {
        $bindUtils = new BindUtils('build-123', true, '/tmp/share');

        // Verify the instance was created successfully by using it
        $source = new class {
            public string $name = 'test';
        };
        $target = new class {
            public ?string $name = null;
        };

        $bindUtils->sync($target, $source);

        self::assertSame('test', $target->name);
    }

    public function testSyncCopiesMissingValuesAndLeavesExistingOnes(): void
    {
        $bindUtils = new BindUtils();

        $source = new class {
            public string $name = 'Alice';
            public int $age = 30;
        };

        $target = new class {
            public ?string $name = null;
            public int $age = 5;
        };

        $bindUtils->sync($target, $source);

        self::assertSame('Alice', $target->name);
        self::assertSame(5, $target->age, 'Existing non-null value must not be overridden');
    }

    public function testSyncMapsViewAndIterableViewProperties(): void
    {
        $bindUtils = new BindUtils();
        BindView::setBindUtils($bindUtils);

        $child = new class {
            public string $id = 'child-id';
        };

        $source = new class($child) {
            public object $child;
            public array $children;

            public function __construct(object $child)
            {
                $this->child = $child;
                $this->children = [$child];
            }
        };

        $target = new class {
            public ?ChildView $child = null;
            #[Type(ChildView::class)]
            public IterableView $children;
        };

        $bindUtils->sync($target, $source);

        self::assertInstanceOf(ChildView::class, $target->child);
        self::assertSame($child, $target->child->source);

        self::assertInstanceOf(IterableView::class, $target->children);
        self::assertCount(1, $target->children->entries);
        self::assertInstanceOf(ChildView::class, $target->children->entries[0]);
        self::assertSame($child, $target->children->entries[0]->source);
    }

    public function testSyncSkipsIncompatibleOrUnsupportedTypes(): void
    {
        $bindUtils = new BindUtils();

        $source = new class {
            public object $incompatible;
            public string $union = 'value';

            public function __construct()
            {
                $this->incompatible = new SourceSubject();
            }
        };

        $target = new class {
            public ?TargetSubject $incompatible = null;
            public int|string|null $union = null;
        };

        $bindUtils->sync($target, $source);

        self::assertNull($target->incompatible);
        self::assertNull($target->union);
    }

    public function testSyncReadsPrivateSourcePropertiesThroughGetters(): void
    {
        $bindUtils = new BindUtils();

        $source = new class {
            private string $name = 'stored';

            public function getName(): string
            {
                return $this->name.'-via-getter';
            }
        };

        $target = new class {
            public ?string $name = null;
        };

        $bindUtils->sync($target, $source);

        self::assertSame('stored-via-getter', $target->name, 'Getters must take priority over direct property access');
    }

    public function testSyncReadsPrivateSourcePropertiesWithoutGetters(): void
    {
        $bindUtils = new BindUtils();

        $source = new class {
            private string $name = 'private-value'; // @phpstan-ignore property.unused
        };

        $target = new class {
            public ?string $name = null;
        };

        $bindUtils->sync($target, $source);

        self::assertSame('private-value', $target->name);
    }

    public function testSyncAllowsAutoConfigurableTargetTypes(): void
    {
        $bindUtils = new BindUtils();
        BindView::setBindUtils($bindUtils);

        $child = new class {
            public string $id = 'child-id';
        };

        $source = new class($child) {
            public object $child;

            public function __construct(object $child)
            {
                $this->child = $child;
            }
        };

        $target = new class {
            public ?ChildView $child = null;
        };

        $bindUtils->sync($target, $source);

        self::assertInstanceOf(ChildView::class, $target->child);
        self::assertSame($child, $target->child->source);
    }
}

final class ChildView extends BindView
{
    public function __construct(public object $source)
    {
        parent::__construct($source);
    }
}

final class SourceSubject
{
}

final class TargetSubject
{
}
