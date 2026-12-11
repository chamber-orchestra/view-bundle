# Upgrade notes

## Unreleased

- **Cache invalidation (required action: none, automatic).** Cache keys changed (`ViewResponseCache::KEY_VERSION` = 2, structured signatures). Entries written by earlier versions are never read again and expire by TTL (default one day). To reclaim space immediately, clear the view cache pool.
- `CachedView::getCacheSignature()` / `PrivateCachedView::getCacheSignature()` now return a JSON-encoded component list instead of `source-signature[@user:..@locale:..]`. Code that compared or parsed these strings must stop doing so.
- Cache keys changed again: `CachedBindView` signatures now include the view class; every signature component is hex-encoded (raw binary signatures no longer throw `JsonException`); `PrivateCachedView` signatures include the user class. Old entries are never read and expire by TTL; clear the pool to reclaim space.
- `CachedView` and `PrivateCachedView` accept a new optional `variation` argument (tenant/security context).
- `ViewResponseCache::getNormalized()` takes optional `$format` and `$context`; a context containing objects/closures/resources disables caching for that call.
- `IterableView::normalize()` now forwards `$format` and `$context` to its entries, and no longer loses entries of generators that repeat keys.
- `ReflectionPropertyAccessor::isWritable()` is the decorated accessor's answer (readonly, private, `private(set)` and get-only hook properties are no longer reported writable); `isReadable()` no longer reports uninitialised or write-only properties as readable.
- Dev: `doctrine/persistence` is a `require-dev` dependency (tests mock `Doctrine\Persistence\Proxy`).
