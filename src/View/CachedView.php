<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\ViewBundle\View;

/**
 * Pairs a source object with the view class that renders it, deferring both the
 * view construction and the signature to the class itself:
 *
 *     return new CachedView($user, UserView::class);
 *
 * The signature combines the view class, UserView::createCacheSignature($user) — no view
 * instance needed — and the optional $variation, so on a cache hit nothing is built and
 * nothing is serialized. Different view classes never share an entry even when their source
 * signatures are equal.
 *
 * Variation contract: anything other than the source state that changes the payload — a
 * tenant, a role set, an ACL decision — must be passed as $variation (e.g. "tenant:42") or the
 * view must not be cached. The cache never inspects voters/ACL on its own. On a miss
 * the view is created via `new UserView($user)` (or the explicit $factory) when the
 * serializer asks for it.
 *
 * CachedView carries no HTTP status or headers; it is always wrapped in the standard
 * DataView envelope. Use ResponseView/DataView directly when a response needs custom
 * status or headers.
 */
final class CachedView implements CachedViewInterface
{
    /** @var (\Closure(): ViewInterface)|null */
    private readonly ?\Closure $factory;

    /**
     * @param object                                      $source    the entity/model the view renders
     * @param class-string<SourceCacheSignatureInterface> $viewClass view class providing the signature and the default construction
     * @param callable(): ViewInterface|null              $factory   overrides the default `new $viewClass($source)`
     * @param int|null                                    $ttl       cache lifetime in seconds, null uses the configured default
     * @param string|null                                 $variation explicit tenant/security context that changes the payload, part of the signature
     */
    public function __construct(
        private readonly object $source,
        private readonly string $viewClass,
        ?callable $factory = null,
        private readonly ?int $ttl = null,
        private readonly ?string $variation = null,
    ) {
        // Runtime guard for callers not covered by static analysis
        // @phpstan-ignore function.alreadyNarrowedType
        if (!\is_a($viewClass, SourceCacheSignatureInterface::class, true)) {
            throw new \InvalidArgumentException(\sprintf('View class "%s" must implement %s to be used with CachedView.', $viewClass, SourceCacheSignatureInterface::class));
        }

        $this->factory = null === $factory || $factory instanceof \Closure ? $factory : $factory(...);
    }

    public function getCacheSignature(): string
    {
        return \json_encode(['view', $this->viewClass, \bin2hex($this->viewClass::createCacheSignature($this->source)), null !== $this->variation ? \bin2hex($this->variation) : null], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES);
    }

    public function getTtl(): ?int
    {
        return $this->ttl;
    }

    public function createView(): ViewInterface
    {
        return null === $this->factory ? new ($this->viewClass)($this->source) : ($this->factory)();
    }

    // Descriptors may hold private source entities. Keep the serialization ban
    // previously enforced by the captured default factory.
    public function __serialize(): never
    {
        throw new \LogicException('Only a rendered view payload may be serialized.');
    }

    /** @param array<array-key, mixed> $data */
    public function __unserialize(array $data): void
    {
        throw new \LogicException('CachedView descriptors must be constructed from a source.');
    }
}
