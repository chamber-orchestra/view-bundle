<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\ViewBundle\Serializer;

use ChamberOrchestra\ViewBundle\View\BindView;
use ChamberOrchestra\ViewBundle\View\DataView;
use ChamberOrchestra\ViewBundle\View\IterableView;
use ChamberOrchestra\ViewBundle\View\ProjectedCollection;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Serializer\SerializerInterface;

/** Streams one data envelope. An exception after the first batch terminates the stream. */
final readonly class JsonCollectionStream
{
    public function __construct(private SerializerInterface $serializer, private NativeProjection $projection)
    {
    }

    /**
     * @param iterable<object>       $sources
     * @param class-string<BindView> $viewClass
     */
    public function response(iterable $sources, string $viewClass, int $batchSize = 256): StreamedResponse
    {
        $chunks = $this->chunks($sources, $viewClass, $batchSize);

        return new StreamedResponse(static function () use ($chunks): void {
            foreach ($chunks as $chunk) {
                echo $chunk;
            }
        }, headers: ['Content-Type' => 'application/json', 'X-Accel-Buffering' => 'no']);
    }

    /**
     * @param iterable<object>       $sources
     * @param class-string<BindView> $viewClass
     *
     * @return \Generator<int, string>
     */
    public function chunks(iterable $sources, string $viewClass, int $batchSize = 256): \Generator
    {
        if ($batchSize < 1 || !\is_subclass_of($viewClass, BindView::class)) {
            throw new \InvalidArgumentException('Expected a positive batch size and a BindView class.');
        }

        return $this->generate($sources, $viewClass, $batchSize);
    }

    /**
     * @param iterable<object>       $sources
     * @param class-string<BindView> $viewClass
     *
     * @return \Generator<int, string>
     */
    private function generate(iterable $sources, string $viewClass, int $batchSize): \Generator
    {
        $prefix = '{"data":[';
        $batch = [];
        foreach ($sources as $source) {
            $batch[] = $source;
            if (\count($batch) === $batchSize) {
                yield $this->encode($batch, $viewClass, $prefix, false);
                $batch = [];
                $prefix = ',';
            }
        }
        if ([] !== $batch) {
            yield $this->encode($batch, $viewClass, $prefix, true);
        } else {
            yield (',' === $prefix ? '' : $prefix).']}';
        }
    }

    /**
     * @param non-empty-list<object> $batch
     * @param class-string<BindView> $viewClass
     */
    private function encode(array $batch, string $viewClass, string $prefix, bool $last): string
    {
        $suffix = $last ? ']}' : '';
        if (\extension_loaded('chamger_orchestra_view')) {
            if (\function_exists('chamger_orchestra_view_try_map_chunk')) {
                $chunk = $this->projection->tryChunk($batch, $viewClass, ',' !== $prefix, $last);
                if (null !== $chunk) {
                    return $chunk;
                }
            } else {
                $json = $this->projection->tryJson(new DataView(new ProjectedCollection($batch, $viewClass)));
                if (null !== $json) {
                    return $prefix.\substr($json, 9, -2).$suffix;
                }
            }
        }

        $json = $this->serializer->serialize(new IterableView($batch, $viewClass), 'json', [
            'json_encode_options' => JsonResponse::DEFAULT_ENCODING_OPTIONS,
        ]);
        if (!\str_starts_with($json, '[') || !\str_ends_with($json, ']') || '' === \trim($contents = \substr($json, 1, -1))) {
            throw new \UnexpectedValueException('Expected a non-empty JSON list for this batch.');
        }

        return $prefix.$contents.$suffix;
    }
}
