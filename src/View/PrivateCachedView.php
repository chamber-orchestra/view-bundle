<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\ViewBundle\View;

use ChamberOrchestra\ViewBundle\Security\SecurityBridge;

/**
 * A CachedView for private payloads — responses that vary per viewing context,
 * in the spirit of Cache-Control "private". The current security user's identity
 * and the current request locale (both resolved through the static bridges filled
 * per request by SetSecuritySubscriber / SetLocalisationSubscriber) become part
 * of the cache signature, so every user gets an isolated entry per locale and can
 * never be served another user's or another locale's payload.
 *
 *     return new PrivateCachedView($article, ArticleView::class);
 *
 * The view class itself can read the same context — use SecurityAwareTrait and
 * LocalisationAwareTrait in its constructor for personalised and localised fields
 * — so nothing has to be passed around. Unauthenticated requests share one guest
 * entry and requests without a locale (CLI) share one no-locale entry; both are encoded
 * as null, so a user whose identifier is "anonymous" or a locale named "default" never
 * reads them.
 *
 * Only the user class, the user identity and the locale are keyed (the class separates
 * firewalls/providers that reuse identifiers). Anything else that changes the payload
 * (tenant, roles, ACL/voter decisions) must be passed as $variation.
 *
 * Private entries multiply per user × locale × entity; they expire after the
 * configured default TTL (one day) — set a shorter per-descriptor TTL for
 * high-cardinality endpoints.
 */
final class PrivateCachedView implements CachedViewInterface
{
    use LocalisationAwareTrait;
    use SecurityAwareTrait;

    private readonly CachedView $inner;

    /**
     * @param object                                      $source    the entity/model the view renders
     * @param class-string<SourceCacheSignatureInterface> $viewClass view class providing the signature and the default construction
     * @param callable(): ViewInterface|null              $factory   overrides the default `new $viewClass($source)`
     * @param int|null                                    $ttl       cache lifetime in seconds, null uses the configured default
     * @param string|null                                 $variation explicit tenant/security context that changes the payload, part of the signature
     */
    public function __construct(
        object $source,
        string $viewClass,
        ?callable $factory = null,
        ?int $ttl = null,
        ?string $variation = null,
    ) {
        $this->inner = new CachedView($source, $viewClass, $factory, $ttl, $variation);
    }

    public function getCacheSignature(): string
    {
        $user = SecurityBridge::getUser();
        $identifier = $user?->getUserIdentifier();
        $locale = self::getLocale();

        // user class separates firewalls/providers that share identifiers; hex keeps binary values JSON-safe
        return \json_encode(
            ['private', $this->inner->getCacheSignature(), null !== $user ? $user::class : null, null !== $identifier ? \bin2hex($identifier) : null, null !== $locale ? \bin2hex($locale) : null],
            \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES,
        );
    }

    public function getTtl(): ?int
    {
        return $this->inner->getTtl();
    }

    public function createView(): ViewInterface
    {
        return $this->inner->createView();
    }
}
