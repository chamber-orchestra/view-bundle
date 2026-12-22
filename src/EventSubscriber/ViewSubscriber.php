<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\ViewBundle\EventSubscriber;

use ChamberOrchestra\ViewBundle\Cache\ViewResponseCache;
use ChamberOrchestra\ViewBundle\Serializer\NativeProjection;
use ChamberOrchestra\ViewBundle\View\CacheableViewInterface;
use ChamberOrchestra\ViewBundle\View\CachedViewInterface;
use ChamberOrchestra\ViewBundle\View\DataView;
use ChamberOrchestra\ViewBundle\View\IterableView;
use ChamberOrchestra\ViewBundle\View\ProjectedCollection;
use ChamberOrchestra\ViewBundle\View\ResponseViewInterface;
use ChamberOrchestra\ViewBundle\View\ViewInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\ViewEvent;
use Symfony\Component\Serializer\SerializerInterface;

#[AsEventListener(ViewEvent::class)]
readonly class ViewSubscriber
{
    private const SERIALIZATION_FORMAT = 'json';

    private ?ViewResponseCache $viewResponseCache;

    public function __construct(
        private SerializerInterface $serializer,
        ?ViewResponseCache $viewResponseCache = null,
        private ?NativeProjection $nativeProjection = null,
    ) {
        $this->viewResponseCache = $viewResponseCache?->isEnabled() ? $viewResponseCache : null;
    }

    public function __invoke(ViewEvent $event): void
    {
        $result = $event->getControllerResult();

        if (!$result instanceof ViewInterface) {
            return;
        }

        $view = $this->wrap($result);

        $json = $result instanceof CacheableViewInterface && null !== $this->viewResponseCache
            ? $this->viewResponseCache->get(
                $result->getCacheSignature(),
                $result instanceof CachedViewInterface ? $result->getTtl() : null,
                fn (): string => $this->serialize($view),
            )
            : $this->serialize($view);

        $event->setResponse(new JsonResponse($json, $view->getStatus(), $view->getHeaders(), true));
    }

    private function wrap(ViewInterface $view): ViewInterface&ResponseViewInterface
    {
        return $view instanceof ResponseViewInterface ? $view : new DataView($view);
    }

    private function serialize(ViewInterface $view): string
    {
        if ($view instanceof DataView && null !== ($json = $this->nativeProjection?->tryJson($view))) {
            return $json;
        }

        // A custom constructor or getter may require PHP binding while the
        // resulting Views still qualify for native JSON. Materialize only once.
        if ($view instanceof DataView && DataView::class === $view::class && $view->data instanceof ProjectedCollection) {
            $collection = $view->data;
            $view = new DataView(new IterableView($collection->sources(), $collection->viewClass()), $view->getStatus(), $view->getHeaders());
            if (null !== ($json = $this->nativeProjection?->tryJson($view))) {
                return $json;
            }
        }

        return $this->serializer->serialize(
            $view,
            self::SERIALIZATION_FORMAT,
            ['json_encode_options' => JsonResponse::DEFAULT_ENCODING_OPTIONS]
        );
    }
}
