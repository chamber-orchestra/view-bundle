<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Unit\PropertyAccessor;

use ChamberOrchestra\ViewBundle\PropertyAccessor\ReflectionPropertyAccessor;
use ChamberOrchestra\ViewBundle\PropertyAccessor\ReflectionService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\PropertyAccess\PropertyAccess;

/**
 * isReadable()/isWritable() must predict what getValue()/setValue() really do for every kind
 * of property: the accessor lives outside the class scope.
 */
final class ReflectionPropertyAccessorKindsTest extends TestCase
{
    /**
     * @return iterable<string, array{string, bool, bool}>
     */
    public static function kinds(): iterable
    {
        yield 'readonly initialised' => ['ro', true, false];
        yield 'private' => ['priv', true, false];
        yield 'public private(set)' => ['aps', true, false];
        yield 'protected protected(set)' => ['pp', true, false];
        yield 'public uninitialised' => ['uninit', false, true];
        yield 'private uninitialised' => ['privUninit', false, false];
        yield 'hook get+set' => ['hookRW', true, true];
        yield 'hook get only' => ['hookGetOnly', true, false];
        yield 'hook set only' => ['hookSetOnly', false, true];
        yield 'readonly uninitialised' => ['roUninit', false, false];
    }

    #[DataProvider('kinds')]
    public function testFlagsMatchRealBehaviour(string $property, bool $readable, bool $writable): void
    {
        $accessor = new ReflectionPropertyAccessor(PropertyAccess::createPropertyAccessor(), new ReflectionService());

        $object = new AccessorKinds();
        self::assertSame($readable, $accessor->isReadable($object, $property), 'isReadable');
        self::assertSame($writable, $accessor->isWritable($object, $property), 'isWritable');

        try {
            $accessor->getValue($object, $property);
            $read = true;
        } catch (\Throwable $e) {
            self::assertNotInstanceOf(\Error::class, $e, 'getValue must fail with an accessor exception, not a raw Error');
            $read = false;
        }
        self::assertSame($readable, $read, 'getValue outcome must match isReadable');

        $object = new AccessorKinds();
        try {
            $accessor->setValue($object, $property, \str_starts_with($property, 'hook') ? 's' : 9);
            $written = true;
        } catch (\Throwable) {
            $written = false;
        }
        self::assertSame($writable, $written, 'setValue outcome must match isWritable');
    }

    public function testChildRedeclarationWinsOverTheParentProperty(): void
    {
        $property = new ReflectionService()->getReflectionProperty(ChildRedeclares::class, 'value');

        self::assertNotNull($property);
        self::assertSame(ChildRedeclares::class, $property->getDeclaringClass()->getName());
        self::assertTrue($property->hasHook(\PropertyHookType::Get));
    }
}

class AccessorKinds
{
    public int $uninit;
    public string $hookRW { get => 'x'; set { } }
    public string $hookGetOnly { get => 'g'; }
    public string $hookSetOnly { set { $this->store = $value; } }
    public readonly int $roUninit;
    private int $privUninit;
    private string $store = '';

    public function __construct(
        public readonly int $ro = 1,
        private int $priv = 2,
        public private(set) int $aps = 3,
        protected protected(set) int $pp = 4,
    ) {
    }
}

class ParentDeclares
{
    public int $value = 1;
}

class ChildRedeclares extends ParentDeclares
{
    public int $value { get => 2; set { } }
}
