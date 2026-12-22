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
