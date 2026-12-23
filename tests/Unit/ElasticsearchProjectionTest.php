<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Unit;

use ChamberOrchestra\ViewBundle\Serializer\ElasticsearchPage;
use ChamberOrchestra\ViewBundle\Serializer\JsonRowProjection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ElasticsearchProjectionTest extends TestCase
{
    public function testSelectsOnlyDeclaredScalarsInHitOrder(): void
    {
        $projection = new JsonRowProjection(['id' => 'string', 'title' => 'string', 'brand' => '?string', 'score' => '?float', 'active' => 'bool', 'price' => 'int']);
        $paths = ['id' => ['_id'], 'brand' => ['_source', 'brand', 'name'], 'score' => ['_score'], 'price' => ['fields', 'price.raw']];
        $hit = [
            '_id' => '003', '_score' => 0.0, '_index' => 'hidden',
            '_source' => ['id' => 'private', 'title' => '雪 <& 🌍', 'brand' => ['name' => 'One', 'cost' => 3], 'active' => false, 'secret' => 'private'],
            'fields' => ['price.raw' => [0], 'cost' => [42]], 'sort' => [9],
        ];
        $other = $hit;
        $other['_id'] = '001';
        $other['_score'] = null;
        unset($other['_source']['brand']);
        $page = ['hits' => ['total' => ['value' => 10000, 'relation' => 'gte'], 'hits' => [$hit, $other, $hit]]];
        $row = ['id' => '003', 'title' => '雪 <& 🌍', 'brand' => 'One', 'score' => 0.0, 'active' => false, 'price' => 0];
        $expected = ['data' => [$row, ['id' => '001', 'title' => '雪 <& 🌍', 'active' => false, 'price' => 0], $row]];
        $result = $projection->elasticsearchResponse($page, $paths);
        self::assertSame('application/json', $result->headers->get('Content-Type'));
        self::assertSame(\json_encode($expected, 15 | \JSON_THROW_ON_ERROR), $result->getContent());
        self::assertSame([9], $page['hits']['hits'][0]['sort']);
    }

    public function testEmptyAndUnboundedPagesAndLiteralNames(): void
    {
        $p = new JsonRowProjection(['a.b' => 'int']);
        self::assertSame('{"data":[]}', $p->elasticsearchResponse(['hits' => ['hits' => []]])->getContent());
        $hit = ['_source' => ['a.b' => 0, 'a' => ['b' => 10]]];
        $page = ['hits' => ['hits' => \array_fill(0, 137, $hit)]];
        self::assertSame(\json_encode(['data' => \array_fill(0, 137, ['a.b' => 0])]), $p->elasticsearchResponse($page)->getContent());
        self::assertSame('{"data":[[]]}', new JsonRowProjection(['note' => '?string'])->elasticsearchResponse(['hits' => ['hits' => [['_source' => []]]]])->getContent());
    }

    public function testFieldsOnlyAndNoSource(): void
    {
        $page = ['hits' => ['hits' => [['_id' => 'a', 'fields' => ['value' => [false]]]]]];
        $projection = new JsonRowProjection(['key' => 'string', 'flag' => 'bool']);
        self::assertSame('{"data":[{"key":"a","flag":false}]}', $projection->elasticsearchResponse($page, ['key' => ['_id'], 'flag' => ['fields', 'value']])->getContent());
    }

    public function testWideProjectionAndReferencesFallBackWithoutExposingExtraData(): void
    {
        $schema = $paths = $expected = [];
        for ($i = 0; $i < 129; ++$i) {
            $schema['id'.$i] = 'string';
            $paths['id'.$i] = ['_id'];
            $expected['id'.$i] = '007';
        }
        $id = '007';
        $page = ['hits' => ['hits' => [['_id' => &$id, '_source' => ['private' => 9]]]]];
        self::assertSame(\json_encode(['data' => [$expected]]), new JsonRowProjection($schema)->elasticsearchResponse($page, $paths)->getContent());
    }

    public static function invalidPages(): iterable
    {
        yield 'missing hits' => [[]];
        yield 'error' => [['error' => ['reason' => 'unavailable'], 'hits' => ['hits' => []]]];
        yield 'invalid shards' => [['_shards' => 'bad', 'hits' => ['hits' => []]]];
        yield 'partial' => [['_shards' => ['failed' => 1], 'hits' => ['hits' => []]]];
        yield 'timed out' => [['timed_out' => true, 'hits' => ['hits' => []]]];
        yield 'not a list' => [['hits' => ['hits' => [2 => []]]]];
        foreach ([null, 42, [], ['_source' => 'bad'], ['_source' => ['id' => '1']], ['_source' => ['id' => null]], ['_source' => ['id' => [2]]]] as $hit) {
            yield [['hits' => ['hits' => [['_source' => ['id' => 1]], $hit]]]];
        }
        foreach ([[1, 2], [1 => 1], [], 1, [[1]]] as $values) {
            yield [['hits' => ['hits' => [['fields' => ['id' => $values]]]]], ['id' => ['fields', 'id']]];
        }
    }

    #[DataProvider('invalidPages')]
    public function testRejectsInvalidPages(array $page, array $paths = []): void
    {
        $this->expectException(\UnexpectedValueException::class);
        new JsonRowProjection(['id' => 'int'])->elasticsearchResponse($page, $paths);
    }

    public static function invalidPaths(): iterable
    {
        foreach ([null, '', [], ['_source'], ['_id', 'extra'], ['_routing'], ['fields', 'x', 'y'], ['_source', ''], ['_source', 1], [1 => '_id']] as $path) {
            yield [['id' => $path]];
        }
        yield [['typo' => ['_id']]];
    }

    #[DataProvider('invalidPaths')]
    public function testValidatesPathsEvenOnEmptyResults(array $paths): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new JsonRowProjection(['id' => 'string'])->elasticsearchResponse(['hits' => ['hits' => []]], $paths);
    }

    public function testInvalidUtf8FailsBeforeReturningAResponse(): void
    {
        $this->expectException(\JsonException::class);
        new JsonRowProjection(['name' => 'string'])->elasticsearchResponse(['hits' => ['hits' => [['_source' => ['name' => "\xff"]]]]]);
    }

    public function testRawProjectionKeepsArbitraryDataPrivateAndAccessible(): void
    {
        $hit = ['_id' => '005', 'sort' => [3, 'a'], 'highlight' => ['a.b' => ['<em>Hi</em>']], '_source' => ['name' => "Тест 🎉 & \"A\"\n", 'private' => true]];
        $data = ['took' => 0, 'timed_out' => false, '_shards' => ['failed' => 0], 'hits' => ['total' => ['value' => 101, 'relation' => 'gte'], 'hits' => \array_fill(0, 137, $hit), 'max_score' => null], 'aggregations' => ['brands' => ['buckets' => [['key' => 'A']]]], 'suggest' => ['test' => []], 'pit_id' => 'private'];
        $p = new JsonRowProjection(['key' => 'string', 'name' => 'string']);
        $paths = ['key' => ['_id']];
        $expected = $p->elasticsearchResponse($data, $paths)->getContent();
        foreach ([$data, \json_encode($data, \JSON_THROW_ON_ERROR | \JSON_PRETTY_PRINT), \json_encode($data, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE)] as $input) {
            self::assertSame($expected, $p->elasticsearchResponse($input, $paths)->getContent());
            $page = new ElasticsearchPage($input);
            self::assertSame($expected, $p->elasticsearchResponse($page, $paths)->getContent());
            self::assertSame(137, $page->hitCount());
            self::assertSame(101, $page->get(['hits', 'total', 'value']));
            self::assertNull($page->get(['hits', 'max_score'], 'missing'));
            self::assertFalse($page->get(['timed_out'], true));
            self::assertSame(0, $page->get(['took'], 4));
            self::assertSame('A', $page->get(['aggregations', 'brands', 'buckets', 0, 'key']));
            self::assertSame([], $page->get(['suggest', 'test']));
            self::assertSame('private', $page->get(['pit_id']));
            self::assertSame('missing', $page->get(['nothing'], 'missing'));
            self::assertSame('<em>Hi</em>', $page->get(['hits', 'hits', 0, 'highlight', 'a.b', 0]));
            self::assertSame([3, 'a'], $page->get(['hits', 'hits', 136, 'sort']));
            self::assertSame($hit, $page->get(['hits', 'hits', 1]));
            self::assertSame('missing', $page->get(['hits', 'hits', 137], 'missing'));
            self::assertSame('missing', $page->get(['hits', 'hits', -1], 'missing'));
            self::assertSame('missing', $page->get(['hits', 'hits', \PHP_INT_MAX], 'missing'));
            self::assertSame($hit, $page->get(['hits', 'hits', '0']));
            self::assertSame($data['hits'], $page->get(['hits']));
            self::assertSame($data, $page->all());
            self::assertSame($expected, $p->elasticsearchResponse($page, $paths)->getContent());
        }
    }

    public function testReadBeforeProjectionAndAggregationOnly(): void
    {
        $page = new ElasticsearchPage('{"aggregations":{"value":1}}');
        self::assertSame(0, $page->hitCount());
        self::assertSame(1, $page->get(['aggregations', 'value']));
        self::assertSame(['aggregations' => ['value' => 1]], $page->all());
        $this->expectException(\UnexpectedValueException::class);
        new JsonRowProjection(['id' => 'int'])->elasticsearchResponse($page);
    }

    public function testRawDuplicateKeysAndEscapedNamesMatchPhp(): void
    {
        $p = new JsonRowProjection(['id' => 'int']);
        foreach (['{"id":1,"id":2}', '{"\u0069d":2}', '{"id":-0}', '{"id":9223372036854775807}'] as $source) {
            $raw = '{"hits":{"hits":[{"_source":'.$source.'}]}}';
            self::assertSame($p->elasticsearchResponse(\json_decode($raw, true, 512, \JSON_THROW_ON_ERROR))->getContent(), $p->elasticsearchResponse($raw)->getContent());
        }
    }

    public static function malformedJson(): iterable
    {
        foreach (['', '{}x', '{"hits":{"hits":[]}} []', '{"hits":{"hits":[]},}', '{"hits":{"hits":[]}}'."\0", '{"hits":{"hits":[]}, "unused":'.\str_repeat('[', 512).\str_repeat(']', 512).'}'] as $raw) {
            yield [$raw];
        }
        foreach (['01', '-.1', '1.', '1e+', 'nul', 'truex', '[1,]', '[,]', '{"abc":}', '"\uD800"', '"\z"', "\"\xff\"", "\"\xed\xa0\x80\"", "\"\n\""] as $invalid) {
            yield ['{"hits":{"hits":[]},"unused":'.$invalid.'}'];
        }
    }

    #[DataProvider('malformedJson')]
    public function testRawRequiresValidJsonEvenOutsideTheProjection(string $raw): void
    {
        $this->expectException(\JsonException::class);
        new JsonRowProjection(['id' => 'int'])->elasticsearchResponse($raw);
    }

    public function testRejectsLateFailureAfterLastHit(): void
    {
        $p = new JsonRowProjection(['id' => 'int']);
        foreach (['"timed_out":true', '"error":false', '"_shards":{"failed":2}', '"hits":{"hits":[{}]}'] as $tail) {
            try {
                $p->elasticsearchResponse('{"hits":{"hits":[{"_source":{"id":1}}]},'.$tail.'}');
                self::fail('Expected a page error.');
            } catch (\UnexpectedValueException) {
                self::addToAssertionCount(1);
            }
        }
    }
}
