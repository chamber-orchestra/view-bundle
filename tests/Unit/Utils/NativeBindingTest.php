<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Unit\Utils;

use ChamberOrchestra\ViewBundle\Utils\BindUtils;
use PHPUnit\Framework\TestCase;
use Symfony\Component\PropertyAccess\Exception\UninitializedPropertyException;

final class NativeBindingTest extends TestCase
{
    public function testPlainPhpBindingKeepsNullCoercionAndExistingValues(): void
    {
        $source = new class {
            public int|string $id = '12';
            public ?string $text = null;
            public array $tags = [1, 2];
        };
        $target = new class {
            public int $id;
            public ?string $text;
            public array $tags = [42];
        };
        $binder = new BindUtils();
        $binder->sync($target, $source);
        self::assertSame(['id' => 12, 'text' => null, 'tags' => [42]], \get_object_vars($target));
        if (!\extension_loaded('chamger_orchestra_view')) {
            self::assertCount(1, new \ReflectionProperty($binder, 'plainPairs')->getValue($binder));
        }
        $source->id = 33;
        $source->text = 'fresh';
        $binder->sync($target, $source);
        self::assertSame(['id' => 12, 'text' => 'fresh', 'tags' => [42]], \get_object_vars($target));
    }

    public function testPlainPhpBindingNeverConsultsMagicIsset(): void
    {
        $source = new class {
            public int $id = 2;

            public function __isset(string $name): bool
            {
                throw new \LogicException();
            }
        };
        $target = new class {
            public int $id;

            public function __isset(string $name): bool
            {
                throw new \LogicException();
            }
        };
        unset($target->id);
        new BindUtils()->sync($target, $source);
        self::assertSame(2, $target->id);
    }

    public function testRepeatedRowsUseOnlyMappedFieldsAndNeverRetainSourceObjects(): void
    {
        $binder = new BindUtils();
        $row = new class {
            public int $id = 10;
            public string $label = 'label';
            public array $tags = ['a'];
            public string $hidden = 'unmapped';
        };
        $template = new class {
            public int $id;
            public ?string $label = 'custom';
            public array $tags;
        };
        foreach ([1, 2, 3] as $id) {
            $row->id = $id;
            $target = clone $template;
            $binder->sync($target, $row);
            self::assertSame(['id' => $id, 'label' => 'custom', 'tags' => ['a']], \get_object_vars($target));
            $target->tags[] = 'b';
        }

        $ref = \WeakReference::create($row);
        unset($row);
        self::assertNull($ref->get());
        $plans = new \ReflectionProperty($binder, 'nativeFields')->getValue($binder);
        self::assertSame(\extension_loaded('chamger_orchestra_view') && \function_exists('chamger_orchestra_view_try_bind') ? [['id', 'label', 'tags']] : [], \array_values($plans));
    }

    public function testGetterAndHooksRunOnceAndInOrderOnRepeatedRows(): void
    {
        $binder = new BindUtils();
        $source = new class {
            public int $id = 10;
            public string $title = 'raw';
            public int $calls = 0;

            public function getTitle(): string
            {
                ++$this->calls;

                return 'from getter';
            }
        };
        $target = new class {
            public ?int $id = null;
            public ?string $title = null {
                set => $this->id.':'.$value;
            }
        };
        foreach ([1, 2] as $call) {
            $copy = clone $target;
            $binder->sync($copy, $source);
            self::assertSame('10:from getter', $copy->title);
            self::assertSame($call, $source->calls);
        }
    }

    public function testValueDependentFallbackKeepsReflectionCoercionAndExceptionOrder(): void
    {
        $binder = new BindUtils();
        $source = new class {
            public int $id = 1;
            public int|string $quantity = 8;
        };
        $target = new class {
            public int $id;
            public int $quantity;
        };
        foreach ([8, '9', 10] as $value) {
            $source->quantity = $value;
            $copy = clone $target;
            $binder->sync($copy, $source);
            self::assertSame((int) $value, $copy->quantity);
        }
        unset($source->quantity);
        $this->expectException(UninitializedPropertyException::class);
        try {
            $binder->sync($target, $source);
        } finally {
            self::assertSame(1, $target->id);
        }
    }
}
