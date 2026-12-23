<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Unit\Serializer;

use ChamberOrchestra\ViewBundle\Serializer\JsonRowProjection;
use PHPUnit\Framework\TestCase;

final class ElasticsearchPlanTest extends TestCase
{
    public function testPlanUsesValidatedFieldPaths(): void
    {
        $projection = new JsonRowProjection(['uid' => 'string', 'title' => 'string']);
        self::assertSame([['uid' => 'string', 'title' => 'string'], ['uid' => ['_id'], 'title' => ['_source', 'title']]], $projection->elasticsearchPlan(['uid' => ['_id']]));
        $this->expectException(\InvalidArgumentException::class);
        $projection->elasticsearchPlan(['uid' => ['sort']]);
    }
}
