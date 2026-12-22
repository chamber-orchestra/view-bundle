<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\ViewBundle\Serializer;

use ChamberOrchestra\ViewBundle\Serializer\Metadata\ViewMetadataFactory;
use ChamberOrchestra\ViewBundle\View\BindView;
use ChamberOrchestra\ViewBundle\View\CacheableViewInterface;
use ChamberOrchestra\ViewBundle\View\DataView;
use ChamberOrchestra\ViewBundle\View\IterableView;
use ChamberOrchestra\ViewBundle\View\NativeScalarViewInterface;
use ChamberOrchestra\ViewBundle\View\ProjectedCollection;
use ChamberOrchestra\ViewBundle\View\ResponseViewInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Serializer\Normalizer\NormalizableInterface;

final class NativeProjection
{
    /** @var array<class-string, list<mixed>> */
    private array $fields = [];

    /** @var array<class-string<BindView>, list<string>> */
    private array $mappedNames = [];

    public function __construct(private readonly ViewMetadataFactory $metadata)
    {
    }

    /**
     * @return array<mixed>|null
     */
    public function tryNormalize(NativeScalarViewInterface|IterableView $view): ?array
    {
        if (!\extension_loaded('chamger_orchestra_view') || !\function_exists('chamger_orchestra_view_try_normalize')
            || null === ($plan = $this->plan($view))) {
            return null;
        }

        /** @var array<mixed>|null $result */
        $result = \chamger_orchestra_view_try_normalize($plan[0], $plan[1]);

        return $result;
    }

    public function tryJson(DataView $view, int $options = JsonResponse::DEFAULT_ENCODING_OPTIONS): ?string
    {
        if (DataView::class !== $view::class || 15 !== $options
            || !\extension_loaded('chamger_orchestra_view') || !\function_exists('chamger_orchestra_view_try_json')
        ) {
            return null;
        }
        if ($view->data instanceof ProjectedCollection) {
            return $this->mapJson($view->data);
        }
        if (null === ($plan = $this->plan($view->data))) {
            return null;
        }

        /** @var string|null $result */
        $result = \chamger_orchestra_view_try_json($plan[0], $plan[1]);

        return $result;
    }

    private function mapJson(ProjectedCollection $collection): ?string
    {
        $sources = $collection->sources();
        $class = $collection->viewClass();
        if (!\function_exists('chamger_orchestra_view_try_map_json')) {
            return null;
        }
        $fields = $this->mappedFields($sources, $class);
        if (null === $fields) {
            return null;
        }

        if ([] === $sources) {
            return '{"data":[]}';
        }

        /** @var string|null $json */
        $json = \chamger_orchestra_view_try_map_json($sources, $class, $fields);

        return $json;
    }

    /**
     * @internal
     *
     * @param non-empty-list<object> $sources
     * @param class-string<BindView> $class
     */
    public function tryChunk(array $sources, string $class, bool $first, bool $last, int $options = JsonResponse::DEFAULT_ENCODING_OPTIONS): ?string
    {
        if (15 !== $options || !\extension_loaded('chamger_orchestra_view')
            || !\function_exists('chamger_orchestra_view_try_map_chunk')
            || null === ($fields = $this->mappedFields($sources, $class))) {
            return null;
        }

        /** @var string|null $json */
        $json = \chamger_orchestra_view_try_map_chunk($sources, $class, $fields, $first, $last);

        return $json;
    }

    /**
     * @param array<mixed>           $sources
     * @param class-string<BindView> $class
     *
     * @return list<string>|null
     */
    private function mappedFields(array $sources, string $class): ?array
    {
        $fields = $this->mappedNames[$class] ?? null;
        if (null === $fields) {
            if (!\is_a($class, NativeScalarViewInterface::class, true)
                || \is_a($class, CacheableViewInterface::class, true)
                || \is_a($class, NormalizableInterface::class, true)
                || \is_a($class, ResponseViewInterface::class, true)) {
                return null;
            }
            if ([] !== $sources) {
                $fields = $this->metadata->getProjectionFields($class);
                if (\count($this->mappedNames) >= 64) {
                    $this->mappedNames = [];
                }
                $this->mappedNames[$class] = $fields;
            }
        }
        if ([] === $sources) {
            return [];
        }
        $first = $sources[\array_key_first($sources)];

        return \is_object($first) && BindView::canProject($class, $first, $fields) ? $fields : null;
    }

    /**
     * @param class-string              $class
     * @param array<class-string, true> $ancestors
     *
     * @return list<mixed>
     */
    private function buildFields(string $class, int &$budget, array $ancestors = []): array
    {
        $fields = $this->metadata->getProjectionFields($class);
        $budget -= \count($fields);
        if ($budget <= 0 || isset($ancestors[$class]) || \count($ancestors) >= 8
            || !\function_exists('chamger_orchestra_view_try_map_json')) {
            return $fields;
        }
        $ancestors[$class] = true;
        $children = $this->metadata->getProjectionChildren($class);
        foreach ($fields as $i => $name) {
            if ($budget > 0 && isset($children[$name])) {
                $child = $children[$name];
                $fields[$i] = [$name, $child, $this->buildFields($child, $budget, $ancestors)];
            }
        }

        return $fields;
    }

    /**
     * @return array{NativeScalarViewInterface|array<mixed>, list<mixed>}|null
     */
    private function plan(mixed $view): ?array
    {
        $row = $view;
        $data = null;
        if ($view instanceof IterableView) {
            if (IterableView::class !== $view::class || !\is_array($view->entries)) {
                return null;
            }
            $data = $view->entries;
            $row = $data[0] ?? null;
        }
        if (!$row instanceof NativeScalarViewInterface || $row instanceof CacheableViewInterface
            || $row instanceof NormalizableInterface || $row instanceof ResponseViewInterface) {
            return null;
        }
        $budget = 1024;
        $fields = $this->fields[$row::class] ??= $this->buildFields($row::class, $budget);

        return [$data ?? $row, $fields];
    }
}
