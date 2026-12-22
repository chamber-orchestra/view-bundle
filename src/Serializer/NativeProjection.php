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
use ChamberOrchestra\ViewBundle\View\CacheableViewInterface;
use ChamberOrchestra\ViewBundle\View\DataView;
use ChamberOrchestra\ViewBundle\View\IterableView;
use ChamberOrchestra\ViewBundle\View\NativeScalarViewInterface;
use ChamberOrchestra\ViewBundle\View\ResponseViewInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Serializer\Normalizer\NormalizableInterface;

final class NativeProjection
{
    /** @var array<class-string, list<string>> */
    private array $fields = [];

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
            || null === ($plan = $this->plan($view->data))) {
            return null;
        }

        /** @var string|null $result */
        $result = \chamger_orchestra_view_try_json($plan[0], $plan[1]);

        return $result;
    }

    /**
     * @return array{NativeScalarViewInterface|array<mixed>, list<string>}|null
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
        $fields = $this->fields[$row::class] ??= \array_column($this->metadata->getMetadata($row::class)->properties, 'name');

        return [$data ?? $row, $fields];
    }
}
