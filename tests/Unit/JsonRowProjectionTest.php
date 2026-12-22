<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Unit;

use ChamberOrchestra\ViewBundle\Serializer\JsonRowProjection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class JsonRowProjectionTest extends TestCase
{
    private const array FIELDS = ['id' => 'int', 'title' => '?string', 'price' => 'float', 'active' => 'bool'];

    public function testExplicitColumnsAndScalarTypes(): void
    {
        $projection = new JsonRowProjection(self::FIELDS);
        $rows = [
            ['active' => false, 'id' => 0, 'price' => 0.0, 'title' => null],
            ['title' => '雪 🌍 & </script>', 'price' => 2.25, 'active' => true, 'id' => \PHP_INT_MAX],
        ];
        $numeric = [[0, null, 0.0, false], [\PHP_INT_MAX, '雪 🌍 & </script>', 2.25, true]];
        $expected = \json_encode(['data' => [
            ['id' => 0, 'price' => 0.0, 'active' => false],
            ['id' => \PHP_INT_MAX, 'title' => '雪 🌍 & </script>', 'price' => 2.25, 'active' => true],
        ]], 15 | \JSON_THROW_ON_ERROR);
        $response = $projection->response($rows);
        self::assertSame('application/json', $response->headers->get('Content-Type'));
        self::assertSame($expected, $response->getContent());
        self::assertSame($expected, $projection->response($numeric, \array_keys(self::FIELDS))->getContent());
        self::assertSame('{"data":[]}', $projection->response([])->getContent());
        self::assertSame('{"data":[[]]}', new JsonRowProjection(['title' => '?string'])->response([['title' => null]])->getContent());
    }

    public function testStreamIsLazyAndBounded(): void
    {
        $seen = 0;
        $rows = (static function () use (&$seen) {
            for ($i = 1; $i <= 5; ++$i) {
                ++$seen;
                yield 0 => [$i];
            }
        })();
        $projection = new JsonRowProjection(['id' => 'int']);
        $chunks = $projection->chunks($rows, 2, ['id']);
        self::assertSame(0, $seen);
        self::assertSame('{"data":[{"id":1},{"id":2}', $chunks->current());
        self::assertSame(2, $seen);
        self::assertSame('{"data":[{"id":1},{"id":2},{"id":3},{"id":4},{"id":5}]}', \implode('', \iterator_to_array($chunks)));
        foreach ([[], [['id' => 1]], [['id' => 1], ['id' => 2]]] as $input) {
            $response = $projection->stream($input, 1);
            self::assertSame('no', $response->headers->get('X-Accel-Buffering'));
            $this->expectOutputStringForStream($response, \json_encode(['data' => $input], \JSON_THROW_ON_ERROR));
        }
    }

    private function expectOutputStringForStream(\Symfony\Component\HttpFoundation\StreamedResponse $response, string $expected): void
    {
        \ob_start();
        try {
            $response->sendContent();
            self::assertSame($expected, \ob_get_contents());
        } finally {
            \ob_end_clean();
        }
    }

    public static function invalidRows(): iterable
    {
        yield 'missing even when nullable' => [[['id' => 1]]];
        yield 'unexpected private field' => [[['id' => 1, 'name' => 'a', 'secret' => 2]]];
        yield 'same width' => [[['id' => 1, 'secret' => 'a']]];
        yield 'numeric without metadata' => [[[1, 'a']]];
        yield 'missing numeric value' => [[[1]], ['id', 'name']];
        yield 'hole' => [[[0 => 1, 2 => 'a']], ['id', 'name']];
        yield 'wrong order' => [[], ['name', 'id']];
        yield 'colliding aliases' => [[], ['id', 'id']];
        yield 'stringified integer' => [[['id' => '1', 'name' => 'a']]];
        yield 'null' => [[['id' => null, 'name' => null]]];
        yield 'object' => [[['id' => 1, 'name' => new \stdClass()]]];
        yield 'array' => [[['id' => 1, 'name' => []]]];
        yield 'bad last row' => [[['id' => 1, 'name' => 'a'], false]];
    }

    #[DataProvider('invalidRows')]
    public function testRejectsShapeChanges(array $rows, ?array $columns = null): void
    {
        $this->expectException(\UnexpectedValueException::class);
        new JsonRowProjection(['id' => 'int', 'name' => '?string'])->response($rows, $columns);
    }

    public function testNoPartialBatchOnError(): void
    {
        $projection = new JsonRowProjection(['id' => 'int']);
        $chunks = $projection->chunks([['id' => 1], ['id' => 2], ['id' => 3], ['id' => 'x']], 2);
        self::assertSame('{"data":[{"id":1},{"id":2}', $chunks->current());
        $this->expectException(\UnexpectedValueException::class);
        $chunks->next();
    }

    public function testInvalidUtf8DoesNotReachResponse(): void
    {
        $this->expectException(\JsonException::class);
        new JsonRowProjection(['name' => 'string'])->response([['name' => "\xff"]]);
    }

    public function testFieldNamesAreEscapedAndTypesAreSnapshotted(): void
    {
        $type = 'int';
        $projection = new JsonRowProjection(['a"<&' => &$type]);
        $type = 'string';
        self::assertSame('{"data":[{"a\u0022\u003C\u0026":1}]}', $projection->response([['a"<&' => 1]])->getContent());
    }

    public function testInvalidSchema(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new JsonRowProjection(['raw' => 'mixed']);
    }

    public function testDefaultBatchLimitsReadAheadAndReleasesCursorOnFailure(): void
    {
        $count = 0;
        $released = false;
        $read = static function () use (&$count, &$released): \Generator {
            try {
                for ($i = 0; $i < 200; ++$i) {
                    ++$count;
                    yield ['id' => 65 === $i ? null : $i];
                }
            } finally {
                $released = true;
            }
        };
        $projection = new JsonRowProjection(['id' => 'int']);
        $chunks = $projection->chunks($read());
        $chunks->current();
        self::assertSame(64, $count);
        try {
            $chunks->next();
            self::fail('Invalid nullable column was accepted.');
        } catch (\UnexpectedValueException) {
            self::assertSame(128, $count);
            self::assertTrue($released);
        }
    }

    public function testWideRowsRetainThePhpFallback(): void
    {
        $row = [];
        for ($i = 0; $i < 129; ++$i) {
            $row['f'.$i] = $i;
        }
        $schema = \array_fill_keys(\array_keys($row), 'int');
        self::assertSame(\json_encode(['data' => [$row]], \JSON_THROW_ON_ERROR), new JsonRowProjection($schema)->response([$row])->getContent());
    }

    public function testNonFiniteFloatIsRejected(): void
    {
        $this->expectException(\JsonException::class);
        new JsonRowProjection(['x' => 'float'])->response([['x' => \INF]]);
    }

    public function testInvalidBatch(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new JsonRowProjection(['id' => 'int'])->stream([], 0);
    }
}
