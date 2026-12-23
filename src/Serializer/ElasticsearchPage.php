<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\ViewBundle\Serializer;

/** Request-local access to the original response, independent of the public projection. */
final class ElasticsearchPage
{
    /** @var array<mixed>|null */
    private ?array $metadata = null;

    /** @var array{int,int}|null Byte offset and length of hits.hits in a validated document. */
    private ?array $range = null;

    /** @var list<int> Alternating byte offsets and lengths, only for indexed raw pages. */
    private array $index = [];

    /** @var array<int, array<mixed>> */
    private array $documents = [];

    /** @param array<mixed>|string $source */
    public function __construct(private array|string $source)
    {
    }

    /** @return array<mixed> */
    public function all(): array
    {
        if (\is_string($this->source)) {
            $this->source = self::decode($this->source);
            $this->metadata = $this->range = null;
            $this->documents = $this->index = [];
        }

        return $this->source;
    }

    /** Number of documents on this page, independent of hits.total. */
    public function hitCount(): int
    {
        if (null !== $this->range) {
            return \intdiv(\count($this->index), 2);
        }
        $hits = $this->get(['hits', 'hits'], []);
        if (!\is_array($hits) || !\array_is_list($hits)) {
            throw new \UnexpectedValueException('Expected an Elasticsearch hit list.');
        }

        return \count($hits);
    }

    /** @param list<int|string> $path Literal object keys and list indexes. An empty path returns the whole response. */
    public function get(array $path, mixed $default = null): mixed
    {
        self::validatePath($path);
        if (\is_array($this->source) || null === $this->range || [] === $path) {
            $value = $this->all();
        } elseif ('hits' !== $path[0] || (isset($path[1]) && 'hits' !== $path[1])) {
            $value = $this->metadata ??= self::decode(\substr_replace($this->source, '[]', ...$this->range));
        } elseif (isset($path[2]) && \is_int($path[2])) {
            $i = $path[2];
            if ($i < 0 || $i >= \intdiv(\count($this->index), 2)) {
                return $default;
            }
            $value = $this->documents[$i] ??= self::decode(\substr($this->source, $this->index[2 * $i], $this->index[2 * $i + 1]));
            $path = \array_slice($path, 3);
        } else {
            $value = $this->all();
        }
        foreach ($path as $key) {
            if (!\is_array($value) || !\array_key_exists($key, $value)) {
                return $default;
            }
            $value = $value[$key];
        }

        return $value;
    }

    /** @param array<mixed> $path */
    private static function validatePath(array $path): void
    {
        if (!\array_is_list($path)) {
            throw new \InvalidArgumentException('Expected an ordered Elasticsearch path.');
        }
        foreach ($path as $key) {
            if (!\is_int($key) && !\is_string($key)) {
                throw new \InvalidArgumentException('Expected a string or integer Elasticsearch path segment.');
            }
        }
    }

    /**
     * @internal
     *
     * @param array<string,string>                           $fields
     * @param array<string,non-empty-list<non-empty-string>> $selectors
     */
    public function tryProject(array $fields, array $selectors, bool $indexHits): ?string
    {
        if (\is_string($this->source) && \extension_loaded('chamger_orchestra_view') && \function_exists('chamger_orchestra_view_try_elasticsearch_json')) {
            /** @var array{0:string,1:int,2:int,3?:list<int>}|null $result */
            $result = \chamger_orchestra_view_try_elasticsearch_json($this->source, $fields, $selectors, $indexHits);
            if (null !== $result) {
                if (isset($result[3])) {
                    $this->range = [$result[1], $result[2]];
                    $this->index = $result[3];
                }

                return $result[0];
            }
        }

        return null;
    }

    /** @return array<mixed> */
    private static function decode(string $source): array
    {
        $data = \json_decode($source, true, 512, \JSON_THROW_ON_ERROR);
        if (!\is_array($data)) {
            throw new \UnexpectedValueException('Expected an Elasticsearch response.');
        }

        return $data;
    }
}
