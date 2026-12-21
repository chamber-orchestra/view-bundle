<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\ViewBundle\Serializer\Metadata;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

final class ViewMetadataFactory
{
    /**
     * @var array<class-string, ViewClassMetadata>
     */
    private array $cache = [];

    /**
     * @var array<class-string, array{className: class-string, properties: list<array{name: string, nullable: bool, hasDefaultValue: bool}>}>|null
     */
    private ?array $warmedCache = null;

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
     */
    private function loadFromWarmedCache(string $className): ?ViewClassMetadata
    {
        if (null === $this->warmCachePath || !\file_exists($this->warmCachePath)) {
            return null;
        }

        // Load warmed cache file once
        if (null === $this->warmedCache) {
            /** @var array<class-string, array{className: class-string, properties: list<array{name: string, nullable: bool, hasDefaultValue: bool}>}> $loaded */
            $loaded = require $this->warmCachePath;
            $this->warmedCache = $loaded;
        }

        if (!isset($this->warmedCache[$className])) {
            return null;
        }

        $data = $this->warmedCache[$className];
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
