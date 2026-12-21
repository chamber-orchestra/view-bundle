<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Integrational\CacheWarmer;

use ChamberOrchestra\ViewBundle\Cache\ViewResponseCache;
use ChamberOrchestra\ViewBundle\DependencyInjection\ChamberOrchestraViewExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

final class EnvironmentConfigurationTest extends TestCase
{
    public function testFalseEnvironmentFlagDisablesResponseCacheAtCompileTime(): void
    {
        $name = 'VIEW_CACHE_ENABLED_'.\bin2hex(\random_bytes(4));
        $_ENV[$name] = 'false';
        try {
            $container = $this->compile(['response_cache' => ['enabled' => '%env(bool:'.$name.')%']]);
            $cache = $container->get(ViewResponseCache::class);
            self::assertInstanceOf(ViewResponseCache::class, $cache);
            $produced = 0;
            $cache->get('same', null, static function () use (&$produced): string { return (string) ++$produced; });
            $cache->get('same', null, static function () use (&$produced): string { return (string) ++$produced; });

            self::assertSame(2, $produced);
        } finally {
            unset($_ENV[$name]);
        }
    }

    public function testEnvironmentPoolSelectsTheActualService(): void
    {
        $name = 'VIEW_CACHE_POOL_'.\bin2hex(\random_bytes(4));
        $_ENV[$name] = 'cache.views';
        try {
            $container = $this->compile(['response_cache' => ['pool' => '%env('.$name.')%']]);
            $cache = $container->get(ViewResponseCache::class);
            self::assertInstanceOf(ViewResponseCache::class, $cache);
            $produced = 0;
            $cache->get('same', null, static function () use (&$produced): string { return (string) ++$produced; });
            $cache->get('same', null, static function () use (&$produced): string { return (string) ++$produced; });

            self::assertSame(1, $produced);
        } finally {
            unset($_ENV[$name]);
        }
    }

    public function testDeclaredEnvironmentWarmupModeIsResolvedDuringCompilation(): void
    {
        $name = 'VIEW_BIND_MODE_'.\bin2hex(\random_bytes(4));
        $_ENV[$name] = 'declared';
        try {
            $container = $this->compile(['bind_cache_warmup' => '%env('.$name.')%']);

            self::assertSame('declared', $container->getDefinition('chamber_orchestra.view_bundle.cache_warmer.bind_utils')->getArgument(3));
        } finally {
            unset($_ENV[$name]);
        }
    }

    public function testInvalidEnvironmentWarmupModeIsRejectedDuringCompilation(): void
    {
        $name = 'VIEW_BIND_MODE_'.\bin2hex(\random_bytes(4));
        $_ENV[$name] = 'invalid';
        try {
            $this->expectException(InvalidConfigurationException::class);

            $this->compile(['bind_cache_warmup' => '%env('.$name.')%']);
        } finally {
            unset($_ENV[$name]);
        }
    }

    /** @param array<string, mixed> $config */
    private function compile(array $config): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.share_dir', \sys_get_temp_dir());
        $container->setParameter('container.build_id', 'env-config');
        $container->register('cache.app', ArrayAdapter::class);
        $container->register('cache.views', ArrayAdapter::class);
        $container->registerExtension(new ChamberOrchestraViewExtension());
        $container->loadFromExtension('chamber_orchestra_view', $config);
        $container->addCompilerPass(new class implements CompilerPassInterface {
            public function process(ContainerBuilder $container): void
            {
                $container->getDefinition(ViewResponseCache::class)->setPublic(true);
                $container->getDefinition('chamber_orchestra.view_bundle.cache_warmer.bind_utils')->setPublic(true);
            }
        });
        $container->compile();

        return $container;
    }
}
