<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\ViewBundle\Utils;

/**
 * The class of an object without the Doctrine proxy in front of it (`Proxies\__CG__\App\User` is `App\User`).
 * It is all the bundle needs from doctrine/common, which is abandoned.
 */
final class RealClass
{
    private const string PROXY_MARKER = '\\__CG__\\';

    /**
     * @return class-string
     */
    public static function of(object $object): string
    {
        $class = $object::class;
        $position = \strrpos($class, self::PROXY_MARKER);

        /** @var class-string $real */
        $real = false === $position ? $class : \substr($class, $position + \strlen(self::PROXY_MARKER));

        return $real;
    }
}
