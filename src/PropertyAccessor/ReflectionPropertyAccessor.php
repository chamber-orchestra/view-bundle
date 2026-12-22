<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\ViewBundle\PropertyAccessor;

use Doctrine\Persistence\Proxy;
use Symfony\Component\PropertyAccess\Exception\NoSuchPropertyException;
use Symfony\Component\PropertyAccess\PropertyAccessorInterface;
use Symfony\Component\PropertyAccess\PropertyPathInterface;

readonly class ReflectionPropertyAccessor implements PropertyAccessorInterface
{
    public function __construct(
        private PropertyAccessorInterface $decorated,
        private ReflectionService $reflectionService,
    ) {
    }

    /**
     * @param object|array<mixed> $objectOrArray
     *
     * @param-out object|array<mixed> $objectOrArray
     */
    public function setValue(object|array &$objectOrArray, string|PropertyPathInterface $propertyPath, mixed $value): void
    {
        if ($objectOrArray instanceof Proxy && !$objectOrArray->__isInitialized()) {
            $objectOrArray->__load();
        }

        $this->decorated->setValue($objectOrArray, $propertyPath, $value);
    }

    /**
     * @param object|array<mixed> $objectOrArray
     *
     * @throws \ReflectionException
     */
    public function getValue(object|array $objectOrArray, string|PropertyPathInterface $propertyPath): mixed
    {
        if ($objectOrArray instanceof Proxy && !$objectOrArray->__isInitialized()) {
            $objectOrArray->__load();
        }

        try {
            return $this->decorated->getValue($objectOrArray, $propertyPath);
        } catch (\Throwable $e) {
            // PHP throws a raw \Error (not an Exception) when reading an inaccessible property directly

            if (!$this->isIntercepted($e, $objectOrArray, $propertyPath)) {
                throw $e;
            }
            // Only fall back when reflection can really read the value: an uninitialised or
            // write-only (set hook without get hook) property would raise a raw \Error
            $property = $this->getReflectionProperty($objectOrArray, (string) $propertyPath);
            if (!\is_object($objectOrArray) || null === $property || !$this->isReflectionReadable($property, $objectOrArray)) {
                throw $e;
            }

            return $property->getValue($objectOrArray);
        }
    }

    /**
     * Writes go through the decorated accessor only (setter or public property), so this is its
     * answer: a reflection-visible property that setValue() cannot write (readonly, private,
     * private(set), get-only hook) is not writable.
     *
     * @param object|iterable<mixed> $objectOrArray
     */
    public function isWritable(object|iterable $objectOrArray, string|PropertyPathInterface $propertyPath): bool
    {
        return $this->decorated->isWritable($objectOrArray, $propertyPath);
    }

    /**
     * Readable through the decorated accessor, or through reflection for non-public properties
     * that hold a value (initialised, or backed by a get hook). Uninitialised and write-only
     * properties are not readable.
     *
     * @param object|iterable<mixed> $objectOrArray
     *
     * @throws \ReflectionException
     */
    public function isReadable(object|iterable $objectOrArray, string|PropertyPathInterface $propertyPath): bool
    {
        if ($this->decorated->isReadable($objectOrArray, $propertyPath)) {
            return true;
        }

        $property = $this->getReflectionProperty($objectOrArray, (string) $propertyPath);

        return \is_object($objectOrArray) && null !== $property && $this->isReflectionReadable($property, $objectOrArray);
    }

    /**
     * Is the property accessible as public of getter method.
     *
     * @param object|iterable<mixed> $objectOrArray
     */
    public function isStrictlyReadable(object|iterable $objectOrArray, string|PropertyPathInterface $propertyPath): bool
    {
        return $this->decorated->isReadable($objectOrArray, $propertyPath);
    }

    private function isReflectionReadable(\ReflectionProperty $property, object $object): bool
    {
        if ($property->isStatic()) {
            return false;
        }

        if ($property->hasHook(\PropertyHookType::Get)) {
            return true;
        }

        return !$property->isVirtual() && $property->isInitialized($object);
    }

    /**
     * @param object|iterable<mixed> $objectOrArray
     *
     * @throws \ReflectionException
     */
    private function getReflectionProperty(object|iterable $objectOrArray, string $propertyPath): ?\ReflectionProperty
    {
        if (false === \is_object($objectOrArray)) {
            return null;
        }

        return $this->reflectionService->getReflectionProperty($objectOrArray, $propertyPath);
    }

    /**
     * @param object|array<mixed> $objectOrArray
     */
    private function isIntercepted(\Throwable $e, object|array $objectOrArray, string|PropertyPathInterface $propertyPath): bool
    {
        if ($e instanceof NoSuchPropertyException) {
            return true;
        }
        $objectType = \get_debug_type($objectOrArray);

        // Both names are literal data. A property path must never be interpreted as a pattern.
        $message = $e->getMessage();
        $path = (string) $propertyPath;

        return 'Cannot access private property '.$objectType.'::$'.$path === $message
            || 'Cannot access protected property '.$objectType.'::$'.$path === $message
            || 'Can\'t get a way to read the property "'.$path.'" in class '.$objectType === $message;
    }
}
