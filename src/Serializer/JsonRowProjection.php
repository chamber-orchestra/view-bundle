<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\ViewBundle\Serializer;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Explicit, scalar-only read model. No getters, type conversions or serializer callbacks. */
final readonly class JsonRowProjection
{
    /** @var non-empty-array<non-empty-string, non-empty-string> */
    private array $fields;

    /** @param array<array-key, mixed> $fields Ordered output aliases with an exact type, e.g. ['id' => 'int', 'note' => '?string']. */
    public function __construct(array $fields)
    {
        $schema = [];
        foreach ($fields as $name => $type) {
            if (!\is_string($name) || '' === $name || !\is_string($type)
                || !\in_array($type, ['int', 'string', 'bool', 'float', '?int', '?string', '?bool', '?float'], true)) {
                throw new \InvalidArgumentException('Expected named scalar columns with exact types.');
            }
            $schema[$name] = $type;
        }
        if ([] === $schema) {
            throw new \InvalidArgumentException('Expected at least one field.');
        }
        $this->fields = $schema;
    }

    /**
     * @param array<mixed>      $rows
     * @param list<string>|null $columns Actual result metadata for numeric rows, in SELECT order
     */
    public function response(array $rows, ?array $columns = null): JsonResponse
    {
        $numeric = $this->numeric($columns);

        return JsonResponse::fromJsonString([] === $rows ? '{"data":[]}' : $this->encode($rows, $numeric, true, true));
    }

    /**
     * Validated input for PaginationBundle's optional single-pass projection.
     *
     * @param array<array-key,mixed> $paths
     *
     * @return array{array<string,string>,array<string,non-empty-list<non-empty-string>>}
     */
    public function elasticsearchPlan(array $paths = []): array
    {
        return [$this->fields, $this->elasticsearchPaths($paths)];
    }

    /**
     * Project a raw or decoded Elasticsearch search response. Unmapped aliases read
     * literal keys under _source. Every path is trusted application configuration.
     *
     * @param array<mixed>|string|ElasticsearchPage $result
     * @param array<array-key, mixed>               $paths  Output alias to a list of exact path segments
     */
    public function elasticsearchResponse(array|string|ElasticsearchPage $result, array $paths = []): JsonResponse
    {
        $selectors = $this->elasticsearchPaths($paths);
        if (!\is_array($result)) {
            $page = \is_string($result) ? new ElasticsearchPage($result) : $result;
            $json = $page->tryProject($this->fields, $selectors, $result instanceof ElasticsearchPage);
            if (null !== $json) {
                return JsonResponse::fromJsonString($json);
            }
            $result = $page->all();
        }
        $shards = $result['_shards'] ?? [];
        if (isset($result['error']) || ($result['timed_out'] ?? false) || !\is_array($shards) || ($shards['failed'] ?? 0)
            || !\is_array($result['hits'] ?? null) || !\is_array($hits = $result['hits']['hits'] ?? null) || !\array_is_list($hits)) {
            throw new \UnexpectedValueException('Expected a complete Elasticsearch search page.');
        }

        if ([] === $hits) {
            return JsonResponse::fromJsonString('{"data":[]}');
        }
        if (\extension_loaded('chamger_orchestra_view') && \function_exists('chamger_orchestra_view_try_elasticsearch')) {
            /** @var string|null $body */
            $body = \chamger_orchestra_view_try_elasticsearch($hits, $this->fields, $selectors);
            if (null !== $body) {
                return JsonResponse::fromJsonString($body);
            }
        }

        $rows = [];
        foreach ($hits as $hit) {
            if (!\is_array($hit)) {
                throw new \UnexpectedValueException('Expected an Elasticsearch hit.');
            }
            $row = [];
            foreach ($selectors as $name => $path) {
                $value = $hit;
                foreach ($path as $part) {
                    if (null === $value) {
                        break;
                    }
                    if (!\is_array($value)) {
                        throw new \UnexpectedValueException('Invalid Elasticsearch field path.');
                    }
                    $value = $value[$part] ?? null;
                }
                if ('fields' === $path[0] && null !== $value) {
                    if (!\is_array($value) || !\array_is_list($value) || 1 !== \count($value)) {
                        throw new \UnexpectedValueException('Expected a single Elasticsearch field value.');
                    }
                    $value = $value[0];
                }
                $row[$name] = $value;
            }
            $rows[] = $row;
        }

        return $this->response($rows);
    }

    /**
     * @param array<array-key, mixed> $paths
     *
     * @return array<string, non-empty-list<non-empty-string>>
     */
    private function elasticsearchPaths(array $paths): array
    {
        $selectors = [];
        foreach ($paths as $name => $path) {
            if (!\is_string($name) || !isset($this->fields[$name]) || !\is_array($path) || !\array_is_list($path)) {
                throw new \InvalidArgumentException('Invalid Elasticsearch field mapping.');
            }
            $segments = [];
            foreach ($path as $part) {
                if (!\is_string($part) || '' === $part) {
                    throw new \InvalidArgumentException('Expected non-empty Elasticsearch path segments.');
                }
                $segments[] = $part;
            }
            if ([] === $segments || !match ($segments[0]) {
                '_id', '_score' => 1 === \count($segments),
                '_source' => \count($segments) >= 2,
                'fields' => 2 === \count($segments),
                default => false,
            }) {
                throw new \InvalidArgumentException('Unsupported Elasticsearch field path.');
            }
            $selectors[$name] = $segments;
        }
        foreach ($this->fields as $name => $_) {
            $selectors[$name] ??= ['_source', $name];
        }

        return $selectors;
    }

    /** Consume and close an executed, dedicated statement, including on failure. */
    public function pdoResponse(\PDOStatement $statement, ?int $maxRows = null): JsonResponse
    {
        try {
            $maxRows ??= \PHP_INT_MAX;
            if ($maxRows < 1) {
                throw new \InvalidArgumentException('Expected a positive page limit.');
            }
            if (\extension_loaded('chamger_orchestra_view') && \function_exists('chamger_orchestra_view_try_pdo')) {
                /** @var string|null $body */
                $body = \chamger_orchestra_view_try_pdo($statement, $this->fields, $maxRows);
                if (null !== $body) {
                    return JsonResponse::fromJsonString($body);
                }
            }
            if ($statement->columnCount() !== \count($this->fields)) {
                throw new \UnexpectedValueException('Unexpected result width.');
            }
            $json = '';
            foreach ($this->chunks($this->fetch($statement, $maxRows), 64, \array_keys($this->fields)) as $part) {
                $json .= $part;
            }

            return JsonResponse::fromJsonString($json);
        } finally {
            $statement->closeCursor();
        }
    }

    /** @return \Generator<int, mixed> */
    private function fetch(\PDOStatement $statement, int $maxRows): \Generator
    {
        // PostgreSQL may issue a catalog query for each getColumnMeta() call.
        $row = $statement->fetch(\PDO::FETCH_ASSOC);
        if (false === $row) {
            if ('00000' !== $statement->errorCode()) {
                throw new \RuntimeException('Unable to read the complete result.');
            }
            $index = 0;
            foreach ($this->fields as $name => $_) {
                $meta = $statement->getColumnMeta($index++);
                if (($meta['name'] ?? null) !== $name) {
                    throw new \UnexpectedValueException('Column aliases or order differ from the declared projection.');
                }
            }

            return;
        }
        if (\array_keys($row) !== \array_keys($this->fields)) {
            throw new \UnexpectedValueException('Column aliases or order differ from the declared projection.');
        }
        yield \array_values($row);
        while (false !== ($row = $statement->fetch(\PDO::FETCH_NUM))) {
            if (0 === --$maxRows) {
                throw new \OverflowException('Result exceeds the page limit.');
            }
            yield $row;
        }
        if ('00000' !== $statement->errorCode()) {
            throw new \RuntimeException('Unable to read the complete result.');
        }
    }

    /**
     * @param iterable<mixed>   $rows
     * @param list<string>|null $columns Actual result metadata for numeric rows
     */
    public function stream(iterable $rows, int $batchSize = 64, ?array $columns = null): StreamedResponse
    {
        $chunks = $this->chunks($rows, $batchSize, $columns);

        return new StreamedResponse(static function () use ($chunks): void {
            foreach ($chunks as $chunk) {
                echo $chunk;
            }
        }, headers: ['Content-Type' => 'application/json', 'X-Accel-Buffering' => 'no']);
    }

    /**
     * @param iterable<mixed>   $rows
     * @param list<string>|null $columns Actual result metadata for numeric rows
     *
     * @return \Generator<int, string>
     */
    public function chunks(iterable $rows, int $batchSize = 64, ?array $columns = null): \Generator
    {
        if ($batchSize < 1) {
            throw new \InvalidArgumentException('Expected a positive batch size.');
        }

        return $this->generate($rows, $batchSize, $this->numeric($columns));
    }

    /** @param list<string>|null $columns */
    private function numeric(?array $columns): bool
    {
        if (null === $columns) {
            return false;
        }
        if ($columns !== \array_keys($this->fields)) {
            throw new \UnexpectedValueException('Column aliases or order differ from the declared projection.');
        }

        return true;
    }

    /**
     * @param iterable<mixed> $rows
     *
     * @return \Generator<int, string>
     */
    private function generate(iterable $rows, int $batchSize, bool $numeric): \Generator
    {
        $first = true;
        $batch = [];
        foreach ($rows as $row) {
            $batch[] = $row;
            if (\count($batch) === $batchSize) {
                yield $this->encode($batch, $numeric, $first, false);
                $first = false;
                $batch = [];
            }
        }
        if ([] !== $batch) {
            yield $this->encode($batch, $numeric, $first, true);
        } else {
            yield $first ? '{"data":[]}' : ']}';
        }
    }

    /** @param non-empty-array<mixed> $rows */
    private function encode(array $rows, bool $numeric, bool $first, bool $last): string
    {
        if (\extension_loaded('chamger_orchestra_view') && \function_exists('chamger_orchestra_view_try_rows')) {
            /** @var string|null $json */
            $json = \chamger_orchestra_view_try_rows($rows, $this->fields, $numeric, $first, $last);
            if (null !== $json) {
                return $json;
            }
        }

        $data = [];
        foreach ($rows as $row) {
            if (!\is_array($row) || \count($row) !== \count($this->fields) || ($numeric && !\array_is_list($row))) {
                throw new \UnexpectedValueException('Unexpected row shape.');
            }
            $item = [];
            $index = 0;
            foreach ($this->fields as $name => $type) {
                $key = $numeric ? $index++ : $name;
                if (!\array_key_exists($key, $row)) {
                    throw new \UnexpectedValueException('Missing projected field.');
                }
                $value = $row[$key];
                if ('?' === $type[0]) {
                    if (null === $value) {
                        continue;
                    }
                    $type = \substr($type, 1);
                }
                if (!\is_scalar($value) || \get_debug_type($value) !== $type) {
                    throw new \UnexpectedValueException('Unexpected projected scalar type.');
                }
                $item[$name] = $value;
            }
            $data[] = $item;
        }

        $flags = JsonResponse::DEFAULT_ENCODING_OPTIONS | \JSON_THROW_ON_ERROR;
        if ($first && $last) {
            return \json_encode(['data' => $data], $flags);
        }

        return ($first ? '{"data":[' : ',').\substr(\json_encode($data, $flags), 1, -1).($last ? ']}' : '');
    }
}
