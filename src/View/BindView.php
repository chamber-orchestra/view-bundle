<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\ViewBundle\View;

use ChamberOrchestra\ViewBundle\Utils\BindUtils;

abstract class BindView extends \stdClass implements ViewInterface
{
    private static ?BindUtils $bindUtils = null;

    public static function setBindUtils(?BindUtils $bindUtils): void
    {
        self::$bindUtils = $bindUtils;
    }

    public function __construct(object $object)
    {
        self::getBindUtils()->sync($this, $object);
    }

    /**
     * @internal
     *
     * @param array<mixed> $sources
     *
     * @return list<self>|null
     */
    public static function tryBindMany(self $first, object $source, array $sources): ?array
    {
        return self::getBindUtils()->tryBindMany($first, $source, $sources);
    }

    /**
     * @internal
     *
     * @param class-string<self> $target
     * @param list<string>       $fields
     */
    public static function canProject(string $target, object $source, array $fields): bool
    {
        return self::getBindUtils()->canProject($target, $source, $fields);
    }

    protected static function getBindUtils(): BindUtils
    {
        return self::$bindUtils ??= new BindUtils();
    }
}
