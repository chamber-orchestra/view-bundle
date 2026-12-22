<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\ViewBundle\Serializer\Metadata;

use ChamberOrchestra\ViewBundle\View\CacheableViewInterface;
use ChamberOrchestra\ViewBundle\View\NativeScalarViewInterface;
use ChamberOrchestra\ViewBundle\View\ResponseViewInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Serializer\Normalizer\NormalizableInterface;

/**
 * @phpstan-type Projection array{list<string>, array<string, class-string>}
 * @phpstan-type WarmedView array{className: class-string, properties: list<array{name: string, nullable: bool, hasDefaultValue: bool}>, projection?: Projection}
 */
final class ViewMetadataFactory
{
    /**
     * @var array<class-string, ViewClassMetadata>
     */
    private array $cache = [];

    /**
     * @var array<class-string, WarmedView>|null
     */
    private ?array $warmedCache = null;

    /** @var array<class-string, Projection> */
    private array $projections = [];

    private readonly ?string $warmCachePath;

    public function __construct(
        #[Autowire('%kernel.share_dir%')]
        ?string $shareDir = null,
        ?string $buildId = null,
    ) {
        $this->warmCachePath = $shareDir && $buildId ? $shareDir."/view_metadata_{$buildId}.php" : null;
    }

    /**
     * @param class-string $className
     */
    public function getMetadata(string $className): ViewClassMetadata
    {
        return $this->cache[$className] ??= $this->load($className);
    }

    /**
     * @param class-string $className
     *
     * @return list<string>
     */
    public function getProjectionFields(string $className): array
    {
        return ($this->projections[$className] ??= $this->projection($className))[0];
    }

    /**
     * @param class-string $className
     *
     * @return array<string, class-string>
     */
    public function getProjectionChildren(string $className): array
    {
        return ($this->projections[$className] ??= $this->projection($className))[1];
    }

    /**
     * @param class-string $className
     *
     * @return Projection
     */
    private function projection(string $className): array
    {
        $entry = $this->warmedEntry($className);
        if (null !== $entry) {
            // Older cache files omit types. Keep their field allowlist and let
            // Symfony handle nested objects until the next warmup.
            return $entry['projection'] ?? [\array_column($entry['properties'], 'name'), []];
        }

        $fields = $children = [];
        // Reuse full metadata during warmup, but do not hydrate it solely for
        // a projection on a cold request. Match load()'s public instance fields.
        $properties = $this->cache[$className]->properties ?? new \ReflectionClass($className)->getProperties(\ReflectionProperty::IS_PUBLIC);
        foreach ($properties as $property) {
            if ($property instanceof \ReflectionProperty) {
                if ($property->isStatic()) {
                    continue;
                }
                $type = $property->getType();
            } else {
                $type = $property->type;
            }
            $fields[] = $property->name;
            if (!$type instanceof \ReflectionNamedType || $type->isBuiltin()) {
                continue;
            }
            $child = $type->getName();
            // An arbitrary type declaration must never trigger an autoload.
            if (\class_exists($child, false) && \is_a($child, NativeScalarViewInterface::class, true)
                && !\is_a($child, CacheableViewInterface::class, true)
                && !\is_a($child, ResponseViewInterface::class, true)
                && !\is_a($child, NormalizableInterface::class, true)
                && !new \ReflectionClass($child)->isAbstract() && !\enum_exists($child, false)) {
                $children[$property->name] = $child;
            }
        }

        return [$fields, $children];
    }

    /**
     * @param class-string $className
     */
    private function load(string $className): ViewClassMetadata
    {
        // Try warmed cache first
        if ($warmed = $this->loadFromWarmedCache($className)) {
            return $warmed;
        }

        // Fall back to reflection
        $reflection = new \ReflectionClass($className);
        $properties = [];

        foreach ($reflection->getProperties(\ReflectionProperty::IS_PUBLIC) as $property) {
            // Skip static properties
            if ($property->isStatic()) {
                continue;
            }

            $type = $property->getType();
            $properties[] = new ViewPropertyMetadata(
                name: $property->getName(),
                type: $type,
                nullable: $type?->allowsNull() ?? true,
                hasDefaultValue: $property->hasDefaultValue(),
            );
        }

        return new ViewClassMetadata($className, $properties);
    }

    /**
     * @param class-string $className
     *
     * @return WarmedView|null
     */
    private function warmedEntry(string $className): ?array
    {
        if (null === $this->warmedCache) {
            if (null === $this->warmCachePath || !\file_exists($this->warmCachePath)) {
                return null;
            }

            /** @var array<class-string, WarmedView> $loaded */
            $loaded = require $this->warmCachePath;
            $this->warmedCache = $loaded;
        }

        return $this->warmedCache[$className] ?? null;
    }

    /**
     * @param class-string $className
     */
    private function loadFromWarmedCache(string $className): ?ViewClassMetadata
    {
        if (null === ($data = $this->warmedEntry($className))) {
            return null;
        }

        $properties = [];

        foreach ($data['properties'] as $propData) {
            $properties[] = new ViewPropertyMetadata(
                name: $propData['name'],
                type: null,  // Type info not needed for normalization
                nullable: $propData['nullable'],
                hasDefaultValue: $propData['hasDefaultValue'],
            );
        }

        return new ViewClassMetadata($data['className'], $properties);
    }
}
