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

    /** @var array<string, list<array{\ReflectionProperty, \ReflectionProperty, string, string, ?string, bool}>> */
    private array $storage = [];

    /** @var array<string, list<string>> Only field names, evicted with their PHP mapping. */
    private array $nativeFields = [];

    /** @var array<class-string<BindView>, array<class-string, list<string>>> */
    private array $approvedProjections = [];

    /** @var array<string, array{\ReflectionClass<object>, \ReflectionClass<object>}> */
    private array $plainPairs = [];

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
     * @internal the first row has already been mapped through sync()
     *
     * @param array<mixed> $sources
     *
     * @return list<BindView>|null
     */
    public function tryBindMany(BindView $first, object $source, array $sources): ?array
    {
        $fields = $this->nativeFields[$first::class.'@'.$source::class] ?? null;
        if (null === $fields || self::class !== $this::class || !\function_exists('chamger_orchestra_view_try_bind_many')) {
            return null;
        }

        /** @var list<BindView>|null $result */
        $result = \chamger_orchestra_view_try_bind_many($first, $sources, $fields);

        return $result;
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

        $cacheKey = $target::class.'@'.$source::class;
        $bindings = $this->storage[$cacheKey] ?? $this->getIntersectedProperties($target, $source, $cacheKey);
        if (isset($this->nativeFields[$cacheKey]) && \function_exists('chamger_orchestra_view_try_bind')
            && \chamger_orchestra_view_try_bind($target, $source, $this->nativeFields[$cacheKey])) {
            return;
        }

        if (isset($this->plainPairs[$cacheKey])) {
            [$out, $in] = $this->plainPairs[$cacheKey];
            if (!$out->isUninitializedLazyObject($target) && !$in->isUninitializedLazyObject($source)) {
                foreach ($bindings as [$dst, $src]) {
                    $name = $dst->name;
                    if (isset($target->{$name})) {
                        continue;
                    }
                    // Uninitialized fields retain the same exception and partial-write order.
                    $value = $source->{$name} ?? $this->readSourceValue($source, $src, '');
                    // Reflection preserves scalar coercion and asymmetric setter visibility.
                    $dst->setValue($target, $value);
                }

                return;
            }
        }

        foreach ($bindings as [$targetProperty, $sourceProperty, $targetGetter, $sourceGetter, $typeName, $public]) {
            // As in PropertyAccessor, a getter takes precedence over the public property.
            $populated = '' !== $targetGetter
                ? null !== $target->{$targetGetter}()
                : $public && $targetProperty->isInitialized($target) && null !== $targetProperty->getValue($target);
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

            if ($public) {
                $targetProperty->setValue($target, $value);
            } else {
                // The accessor takes its subject by reference. Keep the binding target unchanged.
                $subject = $target;
                $this->getAccessor()->setValue($subject, $targetProperty->getName(), $value);
            }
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
     * @internal
     *
     * @param class-string<BindView> $target
     * @param list<string>           $fields
     */
    public function canProject(string $target, object $source, array $fields): bool
    {
        $approved = $this->approvedProjections[$target][$source::class] ?? null;
        if (null !== $approved) {
            return $fields === $approved;
        }
        if (self::class !== $this::class || $source instanceof Proxy || \is_a($target, Proxy::class, true)
            || \str_contains($target, '\\__CG__\\')) {
            return false;
        }
        $key = $target.'@'.$source::class;
        if (!isset($this->storage[$key])) {
            $this->getIntersectedProperties($target, $source, $key);
        }

        if (!isset($this->nativeFields[$key])) {
            return false;
        }

        // Retain only our own immutable field names. Callers can pass arrays containing references.
        $this->approvedProjections[$target][$source::class] = $this->nativeFields[$key];

        return $fields === $this->nativeFields[$key];
    }

    /**
     * @param object|class-string $target
     *
     * @return list<array{\ReflectionProperty, \ReflectionProperty, string, string, ?string, bool}>
     *
     * @throws \ReflectionException
     */
    private function getIntersectedProperties(object|string $target, object $source, string $cacheKey): array
    {
        // Properties are mapped on real classes, but a proxy may supply its own getters.
        $targetClass = \is_string($target) ? $target : RealClass::of($target);
        $sourceClass = RealClass::of($source);
        $properties = $this->loadFromWarmedCache($targetClass.'@'.$sourceClass)
            ?? $this->reflectProperties($targetClass, $sourceClass);

        $bindings = [];
        if ([] !== $properties) {
            $targetReflection = new \ReflectionClass($target);
            $sourceReflection = new \ReflectionClass($source);
            $native = \count($properties) <= 128
                && !$source instanceof Proxy && !$target instanceof Proxy
                && $sourceClass === $source::class && (\is_string($target) || $targetClass === $target::class);
            foreach ($properties as $name => [$targetProperty, $sourceProperty]) {
                $type = $targetProperty->getType();
                $targetGetter = self::resolveGetter($targetReflection, $name);
                $sourceGetter = self::resolveGetter($sourceReflection, $name);
                $typeName = $type instanceof \ReflectionNamedType && !$type->isBuiltin() ? $type->getName() : null;
                $public = $targetProperty->isPublic();
                $bindings[] = [$targetProperty, $sourceProperty, $targetGetter, $sourceGetter, $typeName, $public];

                // The native operation must not bypass accessors, conversions or hooks.
                // The extension also checks each actual value before the first write.
                $native = $native && $public && '' === $targetGetter && '' === $sourceGetter
                    && null === $typeName && $sourceProperty->isPublic() && !$targetProperty->isReadOnly()
                    && !$targetProperty->isStatic() && !$sourceProperty->isStatic()
                    && $targetProperty->name === $name && $sourceProperty->name === $name
                    && !$targetProperty->getHooks() && !$sourceProperty->getHooks();
            }
            if ($native && \extension_loaded('chamger_orchestra_view') && \function_exists('chamger_orchestra_view_try_bind')) {
                $this->nativeFields[$cacheKey] = \array_keys($properties);
            } elseif ($native && $targetReflection->isUserDefined() && $sourceReflection->isUserDefined()
                && !$targetReflection->hasMethod('__isset') && !$sourceReflection->hasMethod('__isset')
                && !$targetReflection->hasMethod('__get') && !$sourceReflection->hasMethod('__get')) {
                $this->plainPairs[$cacheKey] = [$targetReflection, $sourceReflection];
            }
        }

        if (\count($this->storage) >= self::MAX_CACHE_SIZE) {
            $this->approvedProjections = [];
            $oldest = \array_key_first($this->storage);
            unset($this->storage[$oldest], $this->nativeFields[$oldest], $this->plainPairs[$oldest]);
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

            $result[$propertyName] = [
                new \ReflectionProperty($targetData['class'], $targetData['name']),
                new \ReflectionProperty($sourceData['class'], $sourceData['name']),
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
