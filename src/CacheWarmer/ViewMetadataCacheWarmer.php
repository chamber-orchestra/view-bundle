<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\ViewBundle\CacheWarmer;

use ChamberOrchestra\ViewBundle\Serializer\Metadata\ViewMetadataFactory;
use ChamberOrchestra\ViewBundle\View\NativeScalarViewInterface;
use Symfony\Component\HttpKernel\CacheWarmer\CacheWarmerInterface;

final readonly class ViewMetadataCacheWarmer implements CacheWarmerInterface
{
    /**
     * @param array<class-string> $viewClasses
     */
    public function __construct(
        private ViewMetadataFactory $metadataFactory,
        private array $viewClasses,
        private string $shareDir = '',
        private string $buildId = '',
    ) {
    }

    public function isOptional(): bool
    {
        return false;
    }

    /**
     * @return list<string>
     */
    public function warmUp(string $cacheDir, ?string $buildId = null): array
    {
        $metadata = [];

        // Resolve only the configured View classes before planning children.
        // This makes projection eligibility independent of registration order.
        foreach ($this->viewClasses as $className) {
            \class_exists($className);
        }

        foreach ($this->viewClasses as $className) {
            $classMetadata = $this->metadataFactory->getMetadata($className);

            // Emit each class immediately. Only escaped literals survive the pass.
            $properties = $fields = [];
            $project = \is_a($className, NativeScalarViewInterface::class, true);
            foreach ($classMetadata->properties as $property) {
                $name = \var_export($property->name, true);
                if ($project) {
                    $fields[] = $name;
                }
                $nullable = $property->nullable ? 'true' : 'false';
                $default = $property->hasDefaultValue ? 'true' : 'false';
                $properties[] = "['name'=>{$name},'nullable'=>{$nullable},'hasDefaultValue'=>{$default}]";
            }

            $key = \var_export($className, true);
            $class = \var_export($classMetadata->className, true);
            $projection = '';
            if ($project) {
                $children = $this->metadataFactory->getProjectionChildren($className);
                $projection = ",'projection'=>[[".\implode(',', $fields).'],'.([] === $children ? '[]' : \var_export($children, true)).']';
            }
            $metadata[$className] = "{$key}=>['className'=>{$class},'properties'=>[".\implode(',', $properties).']'.$projection.']';
        }

        // Generate optimized PHP file in the share directory, versioned by build ID
        $outputDir = '' !== $this->shareDir ? $this->shareDir : $cacheDir;
        $filename = '' !== $this->buildId ? "view_metadata_{$this->buildId}.php" : 'view_metadata.php';
        $code = "<?php\n\nreturn [\n".\implode(",\n", $metadata)."\n];\n";
        $path = $outputDir.'/'.$filename;

        if (!\is_dir($outputDir)) {
            \mkdir($outputDir, 0o777, true);
        }

        \file_put_contents($path, $code);

        return [$path];
    }
}
