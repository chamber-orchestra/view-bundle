<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\ViewBundle\Cache;

use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * Stores serialized JSON payloads and normalized payloads keyed by view cache signatures.
 *
 * Every stored entry gets an expiration — descriptors without an explicit TTL fall
 * back to the configured default (one day), so the pool never accumulates immortal
 * payloads. Without a pool the cache is transparent: every call produces a fresh
 * payload.
 *
 * Key contract: a key is built from the signature, and — for normalized entries — the
 * serialization format and the serializer context. Only scalar/array/null context values
 * take part in the key; a context holding anything else (closures, services, resources,
 * objects) is never cached, because it cannot be keyed safely. The key carries a version
 * (KEY_VERSION): bump it to invalidate every stored entry after a payload format change.
 *
 * Stampede protection: when the pool is a Symfony cache pool (implements
 * Symfony\Contracts\Cache\CacheInterface — all Symfony adapters do) a miss is computed
 * under the pool's lock with probabilistic early expiration, so concurrent requests
 * produce the payload once. Plain PSR-6 pools keep the unprotected get-or-produce path.
 *
 * The cache does not know about ACL/voters: whatever changes the payload for a given
 * signature must be part of the signature (see CachedView `variation`, PrivateCachedView),
 * or the entry must be invalidated by the application (delete the pool entry / clear the pool).
 */
final readonly class ViewResponseCache
{
    public const int DEFAULT_TTL_SECONDS = 86400; // 24 hours
    public const int KEY_VERSION = 2;

    private const string JSON_KEY_PREFIX = 'chamber_orchestra.view.v'.self::KEY_VERSION.'.json.';
    private const string NORMALIZED_KEY_PREFIX = 'chamber_orchestra.view.v'.self::KEY_VERSION.'.norm.';

    private ?CacheWriteFailureReporter $failureReporter;

    public function __construct(
        private ?CacheItemPoolInterface $pool = null,
        private int $defaultTtl = self::DEFAULT_TTL_SECONDS,
        ?LoggerInterface $logger = null,
    ) {
        $this->failureReporter = null === $logger ? null : new CacheWriteFailureReporter($logger);
    }

    public function isEnabled(): bool
    {
        return null !== $this->pool;
    }

    /**
     * Returns the cached JSON for the signature, producing and storing it on a miss.
     *
     * @param int|null           $ttl     lifetime in seconds; null falls back to the configured default
     * @param \Closure(): string $produce
     */
    public function get(string $signature, ?int $ttl, \Closure $produce): string
    {
        if (null === $this->pool) {
            return $produce();
        }

        // Signatures may contain characters reserved by PSR-6, so hash them into a safe key
        /** @var string $json */
        $json = $this->remember(self::JSON_KEY_PREFIX.\hash('xxh128', $signature), $ttl, $produce, \is_string(...));

        return $json;
    }

    /**
     * Returns the cached normalized payload for the signature, producing and storing it on a miss.
     *
     * Used for per-item caching (e.g. CachedView elements inside collections) where the
     * payload is normalized data rather than an encoded JSON string. The format and the
     * serializer context are part of the key; a context that cannot be keyed safely
     * bypasses the cache.
     *
     * @param int|null            $ttl     lifetime in seconds; null falls back to the configured default
     * @param \Closure(): mixed   $produce
     * @param array<string,mixed> $context the serializer context the payload is produced with
     */
    public function getNormalized(string $signature, ?int $ttl, \Closure $produce, ?string $format = null, array $context = []): mixed
    {
        if (null === $this->pool) {
            return $produce();
        }

        $canonical = [] === $context ? [] : self::canonicalize($context);
        if (null === $canonical) {
            return $produce();
        }

        $key = self::NORMALIZED_KEY_PREFIX.\hash('xxh128', \serialize([$signature, $format, $canonical]));

        return $this->remember($key, $ttl, $produce, static fn (): bool => true);
    }

    /**
     * @param \Closure(): mixed     $produce
     * @param \Closure(mixed): bool $accept  rejects a stored value of an unexpected shape
     */
    private function remember(string $key, ?int $ttl, \Closure $produce, \Closure $accept): mixed
    {
        \assert(null !== $this->pool);
        $ttl ??= $this->defaultTtl;

        if ($this->pool instanceof CacheInterface) {
            $compute = static function (ItemInterface $item) use ($produce, $ttl): mixed {
                $item->expiresAfter($ttl);

                return $produce();
            };

            $value = $this->pool->get($key, $compute, null, $metadata);

            // INF beta forces a recomputation of a corrupted entry
            if (!$accept($value)) {
                $value = $this->pool->get($key, $compute, \INF, $metadata);
            }

            if ($metadata[ItemInterface::METADATA_SAVE_FAILED] ?? false) {
                $this->failureReporter?->report();
            }

            return $value;
        }

        $item = $this->pool->getItem($key);

        if ($item->isHit() && $accept($value = $item->get())) {
            return $value;
        }

        $payload = $produce();

        $item->set($payload);
        $item->expiresAfter($ttl);

        if (!$this->pool->save($item)) {
            $this->failureReporter?->report();
        }

        return $payload;
    }

    /**
     * Build a sorted copy without writing through references in the serializer context.
     * Unsupported values and recursive arrays bypass caching immediately.
     *
     * @param array<array-key, mixed> $context
     * @param array<string, true>     $parents
     *
     * @return array<array-key, mixed>|null
     */
    private static function canonicalize(array $context, array $parents = []): ?array
    {
        $sorted = [];
        foreach ($context as $key => $value) {
            if (null === $value || \is_scalar($value)) {
                $sorted[$key] = $value;
                continue;
            }
            if (!\is_array($value)) {
                return null;
            }

            $path = $parents;
            if (null !== $reference = \ReflectionReference::fromArrayElement($context, $key)) {
                $id = $reference->getId();
                if (isset($path[$id])) {
                    return null;
                }
                $path[$id] = true;
            }
            if (null === $nested = self::canonicalize($value, $path)) {
                return null;
            }

            $sorted[$key] = $nested;
        }

        // Preserve the existing SORT_STRING key format: "10" sorts before "2".
        if (\count($sorted) > 1 && (\count($sorted) > 10 || !\array_is_list($sorted))) {
            \ksort($sorted, \SORT_STRING);
        }

        return $sorted;
    }
}
