<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\ViewBundle\CacheWarmer;

use ChamberOrchestra\ViewBundle\Attribute\BindsFrom;
use ChamberOrchestra\ViewBundle\PropertyAccessor\ReflectionService;
use ChamberOrchestra\ViewBundle\Utils\BindUtils;
use Symfony\Component\HttpKernel\CacheWarmer\CacheWarmerInterface;

final readonly class BindUtilsCacheWarmer implements CacheWarmerInterface
{
    /**
     * @param array<class-string> $viewClasses
     */
    public function __construct(
        private array $viewClasses,
        private string $shareDir = '',
        private string $buildId = '',
        private string $warmupMode = 'all',
    ) {
        if (!\in_array($warmupMode, ['all', 'declared'], true)) {
            throw new \InvalidArgumentException('Bind cache warmup mode must be "all" or "declared".');
        }
    }

    public function isOptional(): bool
    {
        return true;  // Optional since it only optimizes View-to-View mappings
    }

    /**
     * @return list<string>
     */
    public function warmUp(string $cacheDir, ?string $buildId = null): array
    {
        $reflectionService = new ReflectionService();
        $views = \array_unique($this->viewClasses);
        $code = "<?php\n\nreturn [\n";
        $separator = '';
        $properties = [];

        // Pre-compute View-to-View property mappings
        foreach ($views as $targetClass) {
            foreach ($this->getSourceClasses($targetClass, $views) as $sourceClass) {
                $cacheKey = $targetClass.'@'.$sourceClass;

                try {
                    $code .= $separator.\var_export($cacheKey, true).' => '.$this->exportIntersection(
                        $properties[$targetClass] ??= $this->describeProperties($reflectionService, $targetClass),
                        $properties[$sourceClass] ??= $this->describeProperties($reflectionService, $sourceClass),
                    );
                    $separator = ",\n";
                } catch (\Throwable) {
                    // Skip mappings that can't be computed
                    continue;
                }
            }
        }

        // Generate optimized PHP file in the share directory, versioned by build ID
        $outputDir = '' !== $this->shareDir ? $this->shareDir : $cacheDir;
        $filename = '' !== $this->buildId ? "bind_utils_mappings_{$this->buildId}.php" : 'bind_utils_mappings.php';
        $code .= "\n];\n";
        $path = $outputDir.'/'.$filename;

        if (!\is_dir($outputDir)) {
            \mkdir($outputDir, 0o777, true);
        }

        \file_put_contents($path, $code);

        return [$path];
    }

    /**
     * Returns the source classes to pair with a target class.
     * If the target has #[BindsFrom] attributes, only declared sources are used.
     * Otherwise, the default "all" mode falls back to every view class (N²).
     * "declared" skips undeclared pairs; BindUtils still discovers them at runtime.
     *
     * @param class-string        $targetClass
     * @param array<class-string> $views
     *
     * @return array<class-string>
     */
    private function getSourceClasses(string $targetClass, array $views): array
    {
        $reflection = new \ReflectionClass($targetClass);
        $attributes = $reflection->getAttributes(BindsFrom::class);

        if ([] === $attributes) {
            return 'all' === $this->warmupMode ? $views : [];
        }

        /** @var list<class-string> $sourceClasses */
        $sourceClasses = \array_map(
            static fn (\ReflectionAttribute $attr) => $attr->newInstance()->class,
            $attributes
        );

        return \array_unique($sourceClasses);
    }

    /**
     * Resolve and quote each typed field once per warmup, even when its class
     * is paired with every other view as both a source and a target.
     *
     * @param class-string $class
     *
     * @return array<string, array{\ReflectionType, string, string}>
     */
    private function describeProperties(ReflectionService $reflectionService, string $class): array
    {
        $properties = [];
        foreach ($reflectionService->getReflectionProperties($class) as $key => $property) {
            if (null === $type = $property->getType()) {
                continue;
            }
            $properties[$key] = [
                $type,
                \var_export($key, true),
                \var_export($property->getDeclaringClass()->getName(), true),
            ];
        }

        return $properties;
    }

    /**
     * @param array<string, array{\ReflectionType, string, string}> $targetProperties
     * @param array<string, array{\ReflectionType, string, string}> $sourceProperties
     */
    private function exportIntersection(array $targetProperties, array $sourceProperties): string
    {
        $intersection = [];
        foreach (\array_intersect_key($targetProperties, $sourceProperties) as $key => [$targetType, $name, $target]) {
            [$sourceType, , $source] = $sourceProperties[$key];

            if (!BindUtils::isReflectionTypeValidForInitialization($targetType, $sourceType)) {
                continue;
            }

            $intersection[] = "{$name}=>[['class'=>{$target},'name'=>{$name}],['class'=>{$source},'name'=>{$name}]]";
        }

        return '['.\implode(',', $intersection).']';
    }
}
