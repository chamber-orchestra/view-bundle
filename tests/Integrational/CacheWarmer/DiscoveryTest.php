<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Integrational\CacheWarmer;

use ChamberOrchestra\ViewBundle\DependencyInjection\ViewPass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\Config\Resource\FileResource;
use Symfony\Component\Config\Resource\GlobResource;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;

final class DiscoveryTest extends TestCase
{
    public function testPathDiscoveryPreservesExclusionsAndTracksAddedAndChangedFiles(): void
    {
        $directory = \sys_get_temp_dir().'/view_discovery_'.\bin2hex(\random_bytes(8));
        \mkdir($directory);
        $directory = \realpath($directory);
        $namespace = 'ViewDiscovery'.\bin2hex(\random_bytes(8)).'\\';
        $write = static function (string $name) use ($directory, $namespace): void {
            \file_put_contents($directory.'/'.$name.'.php', '<?php namespace '.\rtrim($namespace, '\\').'; class '.$name.' extends \\ChamberOrchestra\\ViewBundle\\View\\View { public ?string $name = null; }');
        };
        $autoload = static function (string $class) use ($directory, $namespace): void {
            if (\str_starts_with($class, $namespace)) {
                require $directory.'/'.\substr($class, \strlen($namespace)).'.php';
            }
        };
        \spl_autoload_register($autoload);

        try {
            $write('AlphaView');
            $write('IgnoredView');
            $timestamp = \time();
            \touch($directory.'/AlphaView.php', $timestamp - 2);
            $load = static function () use ($directory, $namespace): ContainerBuilder {
                $container = new ContainerBuilder();
                foreach (['view_metadata', 'bind_utils'] as $name) {
                    $container->setDefinition('chamber_orchestra.view_bundle.cache_warmer.'.$name, new Definition());
                }
                $prototype = new Definition()->addTag('chamber_orchestra.view')->addTag('container.excluded');
                new PhpFileLoader($container, new FileLocator($directory))->registerClasses($prototype, $namespace, $directory.'/*View.php', $directory.'/IgnoredView.php');
                new ViewPass()->process($container);

                return $container;
            };

            $container = $load();
            foreach (['view_metadata', 'bind_utils'] as $name) {
                self::assertSame([$namespace.'AlphaView'], $container->getDefinition('chamber_orchestra.view_bundle.cache_warmer.'.$name)->getArgument('$viewClasses'));
            }
            $globs = \array_filter($container->getResources(), static fn ($resource): bool => $resource instanceof GlobResource);
            self::assertNotEmpty($globs);
            foreach ($globs as $resource) {
                self::assertTrue($resource->isFresh($timestamp));
            }

            $files = \array_filter($container->getResources(), static fn ($resource): bool => $resource instanceof FileResource && (string) $resource === $directory.'/AlphaView.php');
            self::assertCount(1, $files, 'Removing a view definition must retain full-file invalidation, including private property changes');
            $file = \array_values($files)[0];
            self::assertTrue($file->isFresh($timestamp));
            \touch($directory.'/AlphaView.php', $timestamp + 2);
            \clearstatcache();
            self::assertFalse($file->isFresh($timestamp));

            $write('BetaView');
            self::assertTrue(\array_any($globs, static fn (GlobResource $resource): bool => !$resource->isFresh($timestamp)));
            $rebuilt = $load();
            foreach (['view_metadata', 'bind_utils'] as $name) {
                self::assertSame([$namespace.'AlphaView', $namespace.'BetaView'], $rebuilt->getDefinition('chamber_orchestra.view_bundle.cache_warmer.'.$name)->getArgument('$viewClasses'));
            }
        } finally {
            \spl_autoload_unregister($autoload);
            \array_map(unlink(...), \glob($directory.'/*'));
            \rmdir($directory);
        }
    }
}
