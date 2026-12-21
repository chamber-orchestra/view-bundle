<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\ViewBundle\DependencyInjection;

use ChamberOrchestra\ViewBundle\Attribute\BindsFrom;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;

/**
 * Collects View classes and passes them to cache warmers.
 */
final class ViewPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        $viewClasses = [];

        // Retrieve concrete services tagged with "chamber_orchestra.view" tag
        foreach ($container->getDefinitions() as $id => $definition) {
            if (!$definition->hasTag('chamber_orchestra.view')) {
                continue;
            }

            if (!$definition->hasTag('container.excluded')) {
                throw new InvalidArgumentException(\sprintf('The resource "%s" tagged "chamber_orchestra.view" is missing the "container.excluded" tag.', $id));
            }

            $class = $container->getParameterBag()->resolveValue($definition->getClass());
            if (!\is_string($class) || !$class || $definition->isAbstract()) {
                throw new InvalidArgumentException(\sprintf('The resource "%s" tagged "chamber_orchestra.view" must have a class and not be abstract.', $id));
            }

            $viewClasses[] = $class;

            // Definitions disappear below, but their properties and declared source types
            // still determine the warmed files. Track complete files, including private fields.
            if (null !== $reflection = $container->getReflectionClass($class, false)) {
                $container->addObjectResource($class);
                foreach ($reflection->getAttributes(BindsFrom::class) as $attribute) {
                    // Discovery also runs when optional warmers are disabled. Reading arguments
                    // avoids requiring an optional source package before binding is ever used.
                    $arguments = $attribute->getArguments();
                    $sourceClass = $arguments['class'] ?? $arguments[0] ?? null;
                    if (\is_string($sourceClass) && null !== $container->getReflectionClass($sourceClass, false)) {
                        $container->addObjectResource($sourceClass);
                    }
                }
            }

            // Remove definition - Views are not actual services
            $container->removeDefinition($id);
        }

        $viewClasses = \array_values(\array_unique($viewClasses));
        \sort($viewClasses);

        // Pass collected View classes to cache warmers
        if ($container->hasDefinition('chamber_orchestra.view_bundle.cache_warmer.view_metadata')) {
            $container->getDefinition('chamber_orchestra.view_bundle.cache_warmer.view_metadata')
                ->setArgument('$viewClasses', $viewClasses);
        }

        if ($container->hasDefinition('chamber_orchestra.view_bundle.cache_warmer.bind_utils')) {
            $container->getDefinition('chamber_orchestra.view_bundle.cache_warmer.bind_utils')
                ->setArgument('$viewClasses', $viewClasses);
        }
    }
}
