<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\ViewBundle\View;

use Symfony\Component\Serializer\Normalizer\NormalizableInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/** Defers construction until serialization. Sources must remain stable until then. */
final readonly class ProjectedCollection implements ViewInterface, NormalizableInterface
{
    /**
     * @param array<mixed>           $sources   Source objects, validated lazily by the selected mapper
     * @param class-string<BindView> $viewClass
     */
    public function __construct(private array $sources, private string $viewClass)
    {
        if (!\is_subclass_of($viewClass, BindView::class)) {
            throw new \InvalidArgumentException('Expected a concrete BindView class.');
        }
    }

    /**
     * @internal
     *
     * @return array<mixed>
     */
    public function sources(): array
    {
        return $this->sources;
    }

    /**
     * @internal
     *
     * @return class-string<BindView>
     */
    public function viewClass(): string
    {
        return $this->viewClass;
    }

    /**
     * @param array<string, mixed> $context
     *
     * @return array<mixed>|string|int|float|bool|\ArrayObject<int|string, mixed>|null
     */
    public function normalize(NormalizerInterface $normalizer, ?string $format = null, array $context = []): array|string|int|float|bool|\ArrayObject|null
    {
        return $normalizer->normalize(new IterableView($this->sources, $this->viewClass), $format, $context);
    }
}
