<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Proxies\__CG__\Tests\Unit\Utils {
    class ProxiedEntity extends \Tests\Unit\Utils\ProxiedEntity
    {
    }
}

namespace Tests\Unit\Utils {
    use ChamberOrchestra\ViewBundle\Utils\RealClass;
    use PHPUnit\Framework\TestCase;

    class ProxiedEntity
    {
    }

    final class RealClassTest extends TestCase
    {
        public function testAPlainObjectIsItsOwnClass(): void
        {
            self::assertSame(ProxiedEntity::class, RealClass::of(new ProxiedEntity()));
        }

        public function testADoctrineProxyIsTheClassItStandsFor(): void
        {
            self::assertSame(ProxiedEntity::class, RealClass::of(new \Proxies\__CG__\Tests\Unit\Utils\ProxiedEntity()));
        }
    }
}
