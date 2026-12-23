<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Benchmark;

use ChamberOrchestra\ViewBundle\Serializer\ElasticsearchPage;
use ChamberOrchestra\ViewBundle\Serializer\JsonRowProjection;

require_once \dirname(__DIR__).'/vendor/autoload.php';

// Compare the same output on a decoded page and after decoding a JSON payload.
// Run once without the extension and once per module version.
$projection = new JsonRowProjection([
    'id' => 'string', 'title' => 'string', 'brand' => 'string',
    'price' => 'int', 'active' => 'bool', 'score' => '?float',
]);
$paths = ['id' => ['_id'], 'brand' => ['_source', 'brand', 'name'], 'price' => ['fields', 'price.raw'], 'score' => ['_score']];
$manual = static function (array $page) use ($projection): string {
    $rows = [];
    foreach ($page['hits']['hits'] as $hit) {
        $doc = $hit['_source'];
        $rows[] = [
            'id' => $hit['_id'], 'title' => $doc['title'], 'brand' => $doc['brand']['name'],
            'price' => $hit['fields']['price.raw'][0], 'active' => $doc['active'], 'score' => $hit['_score'],
        ];
    }

    return $projection->response($rows)->getContent();
};
$direct = static fn (array $page): string => $projection->elasticsearchResponse($page, $paths)->getContent();
$module = \phpversion('chamger_orchestra_view') ?: 'php';
echo "module,rows,mode,method,sample,us,peak_bytes\n";
foreach ([20, 50, 100, 500] as $size) {
    $page = ['hits' => ['total' => ['value' => 500, 'relation' => 'eq'], 'hits' => []]];
    for ($i = 0; $i < $size; ++$i) {
        $page['hits']['hits'][] = [
            '_index' => 'products', '_id' => (string) $i, '_score' => $i % 4 ? 1.25 : null,
            '_source' => ['title' => 'Товар '.$i.' <A&B>', 'brand' => ['name' => 'Brand '.$i], 'active' => 0 === $i % 2, 'extra' => 'ignored'],
            'fields' => ['price.raw' => [100 + $i]], 'sort' => [$i, (string) $i],
        ];
    }
    $raw = \json_encode($page, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE);
    $expected = $manual($page);
    foreach (['array', 'decode'] as $mode) {
        $runs = [];
        foreach (['manual' => $manual, 'direct' => $direct] as $method => $fn) {
            $run = 'decode' === $mode ? static fn () => $fn(\json_decode($raw, true, 512, \JSON_THROW_ON_ERROR)) : static fn () => $fn($page);
            if ($run() !== $expected) {
                throw new \LogicException('Different response bytes.');
            }
            $runs[$method] = $run;
        }
        if ('decode' === $mode) {
            $runs['raw'] = static fn () => $projection->elasticsearchResponse($raw, $paths)->getContent();
            $runs['raw_pagination'] = static function () use ($projection, $raw, $paths): string {
                $page = new ElasticsearchPage($raw);
                $body = $projection->elasticsearchResponse($page, $paths)->getContent();
                $last = $page->hitCount() - 1;
                if (500 !== $page->get(['hits', 'total', 'value']) || [$last, (string) $last] !== $page->get(['hits', 'hits', $last, 'sort'])) {
                    throw new \LogicException('Unexpected hit count.');
                }

                return $body;
            };
            foreach ($runs as $run) {
                if ($run() !== $expected) {
                    throw new \LogicException('Different raw response bytes.');
                }
            }
        }
        $iterations = \intdiv(10000, $size);
        for ($sample = 0; $sample < 12; ++$sample) {
            foreach ($sample % 2 ? \array_reverse($runs) : $runs as $method => $run) {
                \memory_reset_peak_usage();
                $before = \memory_get_usage();
                $start = \hrtime(true);
                for ($i = 0; $i < $iterations; ++$i) {
                    $run();
                }
                $us = (\hrtime(true) - $start) / (1000 * $iterations);
                $peak = \memory_get_peak_usage() - $before;
                if ($sample > 0) {
                    \printf("%s,%d,%s,%s,%d,%.3F,%d\n", $module, $size, $mode, $method, $sample, $us, $peak);
                }
            }
        }
    }
}
