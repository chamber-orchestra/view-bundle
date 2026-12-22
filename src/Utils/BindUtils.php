<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\ViewBundle\Utils;

use ChamberOrchestra\ViewBundle\Attribute\Type;
use ChamberOrchestra\ViewBundle\PropertyAccessor\ReflectionPropertyAccessor;
use ChamberOrchestra\ViewBundle\PropertyAccessor\ReflectionService;
use ChamberOrchestra\ViewBundle\View\BindView;
use ChamberOrchestra\ViewBundle\View\CachedView;
use ChamberOrchestra\ViewBundle\View\IterableView;
use ChamberOrchestra\ViewBundle\View\SourceCacheSignatureInterface;
use ChamberOrchestra\ViewBundle\View\ViewInterface;
use Doctrine\Persistence\Proxy;
use Symfony\Component\PropertyAccess\Exception\UninitializedPropertyException;
use Symfony\Component\PropertyAccess\PropertyAccessor;
use Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor;

class BindUtils
{
    private const int CACHE_LIFETIME_SECONDS = 86400; // 24 hours
    private const int MAX_CACHE_SIZE = 1024;

    private string $cacheNamespace;
    private int $cacheLifetime;
    private string $version;
    private ?string $warmCachePath;

    /** @var array<string, list<array{\ReflectionProperty, \ReflectionProperty, string, string, ?string}>> */
    private array $storage = [];

    /** @var array<string, array<string, array{0: array{class: class-string, name: string}, 1: array{class: class-string, name: string}}>>|null */
    private ?array $warmedCache = null;

    /** @var \WeakMap<\ReflectionProperty, \Closure|false> */
    private \WeakMap $iterableMappers;

    private ReflectionService $reflectionService;
    private ?ReflectionPropertyAccessor $accessor = null;

    public function __construct(
        string $buildId = '',
        bool $debug = false,
        ?string $shareDir = null,
    ) {
        $this->version = $buildId;
        $this->cacheLifetime = $debug ? 0 : self::CACHE_LIFETIME_SECONDS;
        $this->cacheNamespace = 'view_bind';
        $this->warmCachePath = $shareDir ? $shareDir."/bind_utils_mappings_{$buildId}.php" : null;
        $this->reflectionService = new ReflectionService();
        $this->iterableMappers = new \WeakMap();
    }

    /**
     * Synchronizes properties from source object to target object by copying matching property values.
     *
     * Only properties with matching names and compatible types are synchronized. If a target property
     * already has a non-null value that is publicly readable, it will not be overwritten.
     *
     * For properties typed as ViewInterface, the appropriate view class is instantiated automatically.
     * For IterableView properties with a #[Type] attribute, typed collections are created.
     *
     * @throws \ReflectionException
     */
    public function sync(object $target, object $source): void
    {
        // Initialize Doctrine proxies once per sync instead of on every property access
        if ($source instanceof Proxy && !$source->__isInitialized()) {
            $source->__load();
        }

        foreach ($this->getIntersectedProperties($target, $source) as [$targetProperty, $sourceProperty, $targetGetter, $sourceGetter, $typeName]) {
            // As in PropertyAccessor, a getter takes precedence over the public property.
            $populated = '' !== $targetGetter
                ? null !== $target->{$targetGetter}()
                : $targetProperty->isPublic() && $targetProperty->isInitialized($target) && null !== $targetProperty->getValue($target);
            if ($populated) {
                continue;
            }

            $value = $this->readSourceValue($source, $sourceProperty, $sourceGetter);
            // Delay autoloading until a non-null value actually needs conversion.
            if (null !== $value && null !== $typeName && \is_a($typeName, ViewInterface::class, true)) {
                $mapper = \is_iterable($value) && \is_a($typeName, IterableView::class, true)
                    ? $this->iterableMappers[$targetProperty] ??= self::createIterableMapper($targetProperty)
                    : false;
                $value = false === $mapper ? new $typeName($value) : new IterableView($value, $mapper);
            }

            $this->writeTargetValue($target, $targetProperty, $value);
        }
    }

    public static function isReflectionTypeValidForInitialization(\ReflectionType $targetType, \ReflectionType $sourceType): bool
    {
        if (!$targetType instanceof \ReflectionNamedType) {
            // union types are not supported for binding
            return false;
        }

        if ($targetType->isBuiltin()) {
            if ($sourceType instanceof \ReflectionUnionType) {
                foreach ($sourceType->getTypes() as $type) {
                    if ($type instanceof \ReflectionNamedType && $type->isBuiltin()) {
                        return true;
                    }
                }
            }

            return $sourceType instanceof \ReflectionNamedType && $sourceType->isBuiltin();
        }

        if (self::isAutoConfigurableType($targetType)) {
            return true;
        }

        $name = $targetType->getName();
        if ($sourceType instanceof \ReflectionNamedType) {
            return \is_a($name, $sourceType->getName(), true);
        }

        if ($sourceType instanceof \ReflectionUnionType) {
            foreach ($sourceType->getTypes() as $type) {
                if ($type instanceof \ReflectionNamedType && \is_a($name, $type->getName(), true)) {
                    return true;
                }
            }
        }

        return false;
    }

    public static function isView(\ReflectionType $type): bool
    {
        // is_a(..., true) otherwise asks every autoloader to resolve "int", "string", etc.
        return $type instanceof \ReflectionNamedType && !$type->isBuiltin() && \is_a($type->getName(), ViewInterface::class, true);
    }

    public static function isAutoConfigurableType(\ReflectionNamedType $type): bool
    {
        if ($type->isBuiltin()) {
            return false;
        }

        $name = $type->getName();

        return \is_a($name, BindView::class, true) || \is_a($name, IterableView::class, true);
    }

    private function writeTargetValue(object $target, \ReflectionProperty $property, mixed $value): void
    {
        if ($property->isPublic()) {
            $property->setValue($target, $value);

            return;
        }

        // Non-public target properties go through the accessor for setter support and proper failures
        $this->getAccessor()->setValue($target, $property->getName(), $value);
    }

    private function readSourceValue(object $source, \ReflectionProperty $property, string $getter): mixed
    {
        if ('' !== $getter) {
            return $source->{$getter}();
        }

        if (!$property->isInitialized($source)) {
            throw new UninitializedPropertyException(\sprintf('The property "%s::$%s" is not initialized.', $property->getDeclaringClass()->getName(), $property->getName()));
        }

        return $property->getValue($source);
    }

    /**
     * @param \ReflectionClass<object> $reflection
     *
     * @return string The getter method name, or an empty string when the property must be read directly
     */
    private static function resolveGetter(\ReflectionClass $reflection, string $propertyName): string
    {
        $suffix = \ucfirst($propertyName);

        foreach (['get', 'is', 'has'] as $prefix) {
            $method = $prefix.$suffix;

            if (!$reflection->hasMethod($method)) {
                continue;
            }

            $reflectionMethod = $reflection->getMethod($method);

            if ($reflectionMethod->isPublic() && !$reflectionMethod->isStatic() && 0 === $reflectionMethod->getNumberOfRequiredParameters()) {
                return $method;
            }
        }

        return '';
    }

    /**
     * Resolve lazily so a null source value or a skipped property never loads the item class.
     * Only the class name is captured. The property key can expire with its binding map.
     */
    private static function createIterableMapper(\ReflectionProperty $property): \Closure|false
    {
        $attribute = $property->getAttributes(Type::class)[0] ?? null;
        if (null === $attribute) {
            return false;
        }

        $type = $attribute->newInstance();
        if ($type->cached) {
            /** @var class-string<SourceCacheSignatureInterface> $viewClass */
            $viewClass = $type->class;

            return static fn (object $v) => new CachedView($v, $viewClass);
        }

        $viewClass = $type->class;

        return static fn (object|array $v) => new $viewClass($v);
    }

    /**
     * @return list<array{\ReflectionProperty, \ReflectionProperty, string, string, ?string}>
     *
     * @throws \ReflectionException
     */
    private function getIntersectedProperties(object $target, object $source): array
    {
        // Properties are mapped on real classes, but a proxy may supply its own getters.
        $cacheKey = $target::class.'@'.$source::class;
        if (isset($this->storage[$cacheKey])) {
            return $this->storage[$cacheKey];
        }

        $targetClass = RealClass::of($target);
        $sourceClass = RealClass::of($source);
        $properties = $this->loadFromWarmedCache($targetClass.'@'.$sourceClass)
            ?? $this->reflectProperties($targetClass, $sourceClass);

        $bindings = [];
        if ([] !== $properties) {
            $targetReflection = new \ReflectionClass($target);
            $sourceReflection = new \ReflectionClass($source);
            foreach ($properties as $name => [$targetProperty, $sourceProperty]) {
                $type = $targetProperty->getType();
                $bindings[] = [
                    $targetProperty, $sourceProperty,
                    self::resolveGetter($targetReflection, $name),
                    self::resolveGetter($sourceReflection, $name),
                    $type instanceof \ReflectionNamedType && !$type->isBuiltin() ? $type->getName() : null,
                ];
            }
        }

        if (\count($this->storage) >= self::MAX_CACHE_SIZE) {
            unset($this->storage[\array_key_first($this->storage)]);
        }

        return $this->storage[$cacheKey] = $bindings;
    }

    /**
     * @param class-string $targetClassName
     * @param class-string $sourceClassName
     *
     * @return array<string, array{\ReflectionProperty, \ReflectionProperty}>
     */
    private function reflectProperties(string $targetClassName, string $sourceClassName): array
    {
        $targetProperties = $this->reflectionService->getReflectionProperties($targetClassName);
        $sourceProperties = $this->reflectionService->getReflectionProperties($sourceClassName);

        $intersection = [];
        $commonProperties = \array_intersect_key($targetProperties, $sourceProperties);

        foreach ($commonProperties as $propertyName => $targetProperty) {
            $sourceProperty = $sourceProperties[$propertyName];

            $targetType = $targetProperty->getType();
            $sourceType = $sourceProperty->getType();

            if (null === $targetType || null === $sourceType) {
                continue;
            }

            if (!self::isReflectionTypeValidForInitialization($targetType, $sourceType)) {
                continue;
            }

            $intersection[$propertyName] = [$targetProperty, $sourceProperty];
        }

        return $intersection;
    }

    /**
     * Load property mappings from warmed cache.
     *
     * @return array<string, array{0: \ReflectionProperty, 1: \ReflectionProperty}>|null
     */
    private function loadFromWarmedCache(string $cacheKey): ?array
    {
        if (null === $this->warmCachePath || !\file_exists($this->warmCachePath)) {
            return null;
        }

        // Load warmed cache file once
        if (null === $this->warmedCache) {
            /** @var array<string, array<string, array{0: array{class: class-string, name: string}, 1: array{class: class-string, name: string}}>> $loaded */
            $loaded = require $this->warmCachePath;
            $this->warmedCache = $loaded;
        }

        if (!isset($this->warmedCache[$cacheKey])) {
            return null;
        }

        $cached = $this->warmedCache[$cacheKey];
        $result = [];

        // Reconstruct ReflectionProperty objects from cached data
        foreach ($cached as $propertyName => $data) {
            [$targetData, $sourceData] = $data;

            $targetReflection = new \ReflectionClass($targetData['class']);
            $sourceReflection = new \ReflectionClass($sourceData['class']);

            $result[$propertyName] = [
                $targetReflection->getProperty($targetData['name']),
                $sourceReflection->getProperty($sourceData['name']),
            ];
        }

        return $result;
    }

    private function getAccessor(): ReflectionPropertyAccessor
    {
        if (null !== $this->accessor) {
            return $this->accessor;
        }

        $accessorPrefixes = ['get', 'is', 'has'];
        $disabledMutatorPrefixes = ['-', '-'];

        $readExtractor = new ReflectionExtractor(
            [],
            $accessorPrefixes,
            $disabledMutatorPrefixes,
            false,
            ReflectionExtractor::ALLOW_PRIVATE | ReflectionExtractor::ALLOW_PROTECTED | ReflectionExtractor::ALLOW_PUBLIC,
            null,
            ReflectionExtractor::DISALLOW_MAGIC_METHODS
        );

        $writeExtractor = new ReflectionExtractor(
            ['set'],
            $accessorPrefixes,
            $disabledMutatorPrefixes,
            false,
            ReflectionExtractor::ALLOW_PUBLIC,
            null,
            ReflectionExtractor::DISALLOW_MAGIC_METHODS
        );

        $cache = '' !== $this->version
            ? PropertyAccessor::createCache($this->cacheNamespace, $this->cacheLifetime, $this->version)
            : null;

        $propertyAccessor = new PropertyAccessor(
            ReflectionExtractor::DISALLOW_MAGIC_METHODS,
            PropertyAccessor::THROW_ON_INVALID_INDEX | PropertyAccessor::THROW_ON_INVALID_PROPERTY_PATH,
            $cache,
            $readExtractor,
            $writeExtractor
        );

        return $this->accessor = new ReflectionPropertyAccessor($propertyAccessor, $this->reflectionService);
    }
}
