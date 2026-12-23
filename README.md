[![PHP Composer](https://github.com/chamber-orchestra/view-bundle/actions/workflows/php.yml/badge.svg)](https://github.com/chamber-orchestra/view-bundle/actions/workflows/php.yml)
[![PHPStan](https://img.shields.io/badge/PHPStan-max-brightgreen.svg)](https://phpstan.org/)
[![PHP-CS-Fixer](https://img.shields.io/badge/code%20style-PER--CS%20%2F%20Symfony-blue.svg)](https://cs.symfony.com/)
[![Latest Stable Version](https://img.shields.io/packagist/v/chamber-orchestra/view-bundle.svg)](https://packagist.org/packages/chamber-orchestra/view-bundle)
[![Total Downloads](https://img.shields.io/packagist/dt/chamber-orchestra/view-bundle.svg)](https://packagist.org/packages/chamber-orchestra/view-bundle)
[![License: MIT](https://img.shields.io/badge/License-MIT-blue.svg)](LICENSE)
[![PHP 8.5+](https://img.shields.io/badge/PHP-8.5%2B-777BB4.svg)](https://www.php.net/)
[![Symfony 8.2](https://img.shields.io/badge/Symfony-8.2-000000.svg)](https://symfony.com/)

# ChamberOrchestra View Bundle

A Symfony bundle that provides a **typed view layer for JSON API responses**. Define response shapes as PHP classes, return them from controllers, and let the bundle handle serialization automatically — no manual `JsonResponse` construction needed.

Built for **Symfony 8.2** and **PHP 8.5+**, the bundle eliminates boilerplate in REST API controllers by introducing view models with automatic property binding, collection mapping, and production-ready cache warming.

## 8.2.5 — Single-pass Elasticsearch cursor projection

Pass `JsonRowProjection::elasticsearchPlan()` to PaginationBundle 8.2.6 for single-pass cursor pages with the optional `chamger_orchestra_view` 0.6.0 extension. Use `projectedJson` when available and the existing `viewSource()` projection otherwise. Keep the same field allowlist for both paths.

[Changes since v8.2.4](https://github.com/chamber-orchestra/view-bundle/compare/v8.2.4...v8.2.5)

## Optional native binding and JSON

The [stable 0.6.0 extension](https://github.com/chamber-orchestra/chamger-orchestra-view/releases/tag/v0.6.0)
supports PHP 8.5 and 8.6. It is optional. Standard Composer installations use
the PHP implementation. Loading the extension enables eligible batch bindings.

### Install with PIE

Install [PIE](https://php.github.io/pie/) and the development tools for the target PHP installation
(`phpize`, `php-config`, a C compiler, make, autoconf, libtool and unzip). Run these commands in the
same environment as the PHP process that serves the application.

```sh
php -v
php-config --version
pie install chamber-orchestra/chamger-orchestra-view:0.6.0
php --ri chamger_orchestra_view
php -r 'echo phpversion("chamger_orchestra_view") ?: "not loaded", PHP_EOL;'
```

The last command should print `0.6.0`. The spelling **chamger** is intentional
in the [PIE package](https://packagist.org/packages/chamber-orchestra/chamger-orchestra-view)
and the PHP module. The Symfony configuration key remains `chamber_orchestra_view`.

Build separately for each PHP version, CPU architecture and thread safety mode.
If you manage INI files yourself, add `--skip-enable-extension` to the PIE install
command and enable `extension=chamger_orchestra_view.so` once in the target PHP
configuration. Check `php --ini` for the CLI configuration. PHP-FPM may use a
different configuration directory. Reload PHP-FPM and restart long-running workers
after installing or upgrading. Verify the module version in the serving process too.

For a manual build and the PHPT suite, see [Build and test](ext/chamger_orchestra_view/README.md#build-and-test).

### Direct and streaming JSON on PHP 8.5 and 8.6

Implement `NativeScalarViewInterface` on a data-only View to opt in to scalar
normalization and direct JSON responses. This bypasses custom serializer logic
on eligible HTTP responses. Only opt in when every selected public field is safe
to expose without serializer groups, redaction or custom normalizers.

The extension emits complete stream fragments and reuses up to four checked
mappings within a PHP request. It writes common JSON keys and UTF-8 strings
up to 4096 bytes directly. Little-endian AArch64 builds also use NEON for
ASCII strings with up to 32 escapes. The bundle detects each helper at runtime
and remains compatible with version 0.3.0 on PHP 8.6. No FFI is required.

```php
use ChamberOrchestra\ViewBundle\Serializer\JsonCollectionStream;
use ChamberOrchestra\ViewBundle\View\ProjectedCollection;

// Array of source objects, serialized on demand.
return new ProjectedCollection($products, ProductView::class);

// Alternatively, inject JsonCollectionStream $stream for an iterable.
return $stream->response($products, ProductView::class, 256);
```

Eligible flat rows use direct projection. Other rows retain the regular
binding path. Nested typed Views require explicit opt-in on each class.
Sources must remain stable until serialization. With streaming, an error
after the first batch can leave an incomplete response. Use the buffered
variant when you must validate the entire response before sending headers.

### Flat Doctrine results without per-row objects

Use `JsonRowProjection` for read-only endpoints whose public fields and JSON types
are known in advance. It returns a Symfony response directly. No additional
Doctrine dependency is required by the bundle. Version 0.4.0 includes native scalar row encoding.
Direct PDO reads need PHP 8.5.12 or later and PDO headers at build time. Earlier
8.5 releases use the PHP cursor loop with native batch encoding when available.
Earlier modules use PHP for any missing helper.

With Doctrine ORM, keep the existing scoped query, filters, parameters and order.
Select only the public scalar aliases. Each result row becomes one JSON item,
so joins that multiply rows must be handled by the query.

~~~php
use ChamberOrchestra\ViewBundle\Serializer\JsonRowProjection;

$projection = new JsonRowProjection([
    'id' => 'int',
    'title' => 'string',
    'priceCents' => 'int',
    'note' => '?string',
]);

// $queryBuilder is an authorized, ordered ORM QueryBuilder with root alias p.
$query = (clone $queryBuilder)
    ->select('p.id AS id, p.title AS title, p.priceCents AS priceCents, p.note AS note')
    ->getQuery();

return $projection->response($query->getArrayResult());
~~~

For an already authorized DBAL query, use `$projection->response($result->fetchAllAssociative())`
for small pages. For larger pages, use numeric rows only with the ordered names
read from the same result. This requires a DBAL version and driver that support
`getColumnName()`. Never substitute a hardcoded list for the actual metadata.

~~~php
try {
    $columns = [];
    for ($i = 0, $count = $result->columnCount(); $i < $count; ++$i) {
        $columns[] = $result->getColumnName($i);
    }

    return $projection->response($result->fetchAllNumeric(), $columns);
} finally {
    $result->free();
}
~~~

For a dedicated PDO list query, `pdoResponse()` consumes and closes an already
executed statement, even on error. Use the same projection as above. Bind the
authorized scope and put the page size in SQL. Direct PDO bypasses ORM filters
and DBAL middleware. Apply all access rules and soft-delete filters explicitly.

~~~php
// Use the page size validated by the application.
$stmt = $pdo->prepare(
    'SELECT id, title, price_cents AS "priceCents", note FROM products
     WHERE tenant_id = ? AND deleted_at IS NULL ORDER BY id LIMIT ?'
);
$stmt->bindValue(1, $authorizedTenantId, PDO::PARAM_INT);
$stmt->bindValue(2, $pageSize, PDO::PARAM_INT);
$stmt->execute();

return $projection->pdoResponse($stmt);
~~~

Pass a fresh, unread result with matching aliases in projection order and
exact PHP scalar types. By default the whole result is returned. Pages of
20–100 rows are typical, and larger pages work the same way. An explicit
positive `maxRows` guard raises `OverflowException` on the first excess row.
The driver may buffer the query and the complete JSON body occupies memory.
Use SQL pagination for lists and streaming for large exports.

The optional native path reads a lazy row at a time. PHP alone and older
extension builds use batches of up to 64 rows. For nonempty pages the first
row supplies the aliases. Empty pages in PHP require `getColumnMeta()`.
On PostgreSQL, per-column metadata lookups can add catalog queries, so prefer
named DBAL rows or this PDO method over a numeric path that needs such lookups.

For exports, read a bounded batch at a time. This example opens the cursor when
Symfony starts sending the response and closes it even on projection errors.
Some database drivers may buffer the result internally.

~~~php
$rows = static function () use ($connection, $sql, $params, $types): \Generator {
    $result = $connection->executeQuery($sql, $params, $types);
    try {
        yield from $result->iterateAssociative();
    } finally {
        $result->free();
    }
};

return $projection->stream($rows(), batchSize: 64);
~~~

Use unique, case-sensitive result aliases. Named rows are reordered to match the
schema. Missing and extra fields are rejected. Types are exact `int`, `float`, `bool`, `string`
with optional `?` for nullable values. A driver returning numbers as strings needs
explicit conversion or a string schema. Nulls are omitted. An all-null row
encodes as `[]`, consistent with the flat View path. Invalid UTF-8 and non-finite
numbers raise a JSON exception. A stream can be incomplete on later errors.

The schema must be server-defined. These direct responses bypass View binding,
custom normalizers, cache hooks and field-level decisions. Keep the regular
View path if an endpoint relies on them. DBAL queries must explicitly enforce
all tenant, authorization and soft-delete constraints that ORM filters supply.

### Elasticsearch search pages

Install ViewBundle with `composer require 'chamber-orchestra/view-bundle:^8.2.5'`.
[Extension 0.6.0](#install-with-pie) accelerates raw JSON and decoded hits on PHP 8.5 and 8.6.
With module 0.4.0 or no module, the same bundle API falls back to PHP.

For a flat list endpoint, pass the complete JSON response from the
[Elasticsearch PHP client](https://www.elastic.co/docs/reference/elasticsearch/clients/php/connecting)
directly. The bundle has no dependency on the client. If your application already
has a decoded associative array you can pass it instead.

~~~php
use ChamberOrchestra\ViewBundle\Serializer\JsonRowProjection;

// $params already includes tenant and access filters, sorting and page size.
$params['body']['_source'] = ['title', 'brand.name', 'active'];
$params['body']['fields'] = ['price_cents'];
$raw = $client->search($params)->asString();

$projection = new JsonRowProjection([
    'id' => 'string',
    'title' => 'string',
    'brand' => '?string',
    'price' => 'int',
    'active' => 'bool',
    'score' => '?float',
]);
$paths = [
    'id' => ['_id'],
    'brand' => ['_source', 'brand', 'name'],
    'price' => ['fields', 'price_cents'],
    'score' => ['_score'],
];

return $projection->elasticsearchResponse($raw, $paths);
~~~

#### Totals, aggregations and individual hits

When the application also needs search metadata or a cursor, replace the
return statement above with the following code. Keep the same raw string
and project **before** reading from the page.


With PaginationBundle 8.2.6, supply
`projection: $projection->elasticsearchPlan($paths)` to `ElasticsearchSearch`.
Use `asString()`, `raw_json: true` and `single_pass: true`. The optional
`chamger_orchestra_view` 0.6.0 extension reads cursor boundaries and
projects the visible page in one pass. Pass a non-null `$result->projectedJson`
to `JsonResponse::fromJsonString()`. Otherwise call
`$projection->elasticsearchResponse($result->viewSource(), $paths)` before
iterating. Use the same trusted fields and paths for both. Never send the raw
search response or private PIT state to clients.

~~~php
use ChamberOrchestra\ViewBundle\Serializer\ElasticsearchPage;

$page = new ElasticsearchPage($raw);
$response = $projection->elasticsearchResponse($page, $paths);

$total = $page->get(['hits', 'total']); // Preserve value and relation (eq or gte).
$buckets = $page->get(['aggregations', 'brands', 'buckets'], []);
$suggestions = $page->get(['suggest'], []);
$firstHighlight = $page->get(['hits', 'hits', 0, 'highlight', 'title'], []);
$last = $page->hitCount() - 1;
$sort = $last >= 0 ? $page->get(['hits', 'hits', $last, 'sort']) : null;

// Use these values internally, e.g. to build an authorized search_after cursor.
return $response;
~~~

- `hitCount()` counts documents on this page. `hits.total` may be absent or a lower bound. Use the complete sort tuple for the next request and keep the query and ordering consistent.
- `get()` accepts any path, including `_shards`, `took`, `pit_id`, `inner_hits` and custom plugin data. Use integer list indexes and literal keys. A missing path returns the supplied default (otherwise `null`). An explicit `null` stays null. Access also works for aggregation-only responses without projecting a list.
- On the native raw path, the first metadata lookup decodes and caches the response outside `hits.hits`. A lookup with an integer hit index decodes and caches only that document. Passing the raw string directly avoids building a document index.
- `all()`, `get([])`, reading the entire `hits` or `hits.hits` subtree, or reading before projection materializes the complete response once. For bulk work across all documents prefer `all()`. Keep the page local to the request.
- Access to page data never adds it to the HTTP body. Only return reviewed public fields. Never expose a generic user-controlled path, raw page, private fields or diagnostic data. Authorize the query first. Direct JSON bypasses serializer groups, normalizers and redaction.

#### Projection contract

- The result contains one `data` list in hit order, including duplicates. Set the page size in Elasticsearch. There is no cutoff at 100 hits.
- Each alias defaults to a literal key under `_source`. Use separate segments for nested properties. A dotted segment such as `price.raw` is a single key. Only explicitly mapped `_id` and `_score` select hit metadata.
- [Elasticsearch fields](https://www.elastic.co/docs/reference/elasticsearch/rest-apis/retrieve-selected-fields) must contain one value per selected field. Empty and multi-value arrays fail. Missing or null values are omitted for nullable aliases. Required values and PHP scalar types are checked without coercion.
- Invalid mappings raise `InvalidArgumentException`. A timeout, failed shard, malformed page or invalid value raises `UnexpectedValueException`. Invalid JSON or encoding errors raise `JsonException`. The method returns a complete response or throws.
- The raw helper scans the complete JSON, validates skipped values and writes selected scalars in schema order. It delegates escaped string tokens to PHP's JSON extension. Escaped keys, duplicate watched keys, deeply nested documents, unsupported paths and wide schemas take the checked PHP fallback. Invalid input never yields a partial response.

#### Measuring raw JSON projection

Run `php -d opcache.enable_cli=1 -d opcache.jit=off benchmark/ElasticsearchProfile.php`
with and without the matching extension. The benchmark checks identical response
bytes for 20, 50, 100 and 500 hits. It also verifies the total and final sort tuple.
Compare `decode/direct` (full JSON decoding plus native hit projection), `decode/raw`
and `decode/raw_pagination` (raw projection plus both lookups).

Local medians from 33 samples per case on PHP 8.6.0, Apple Silicon, CLI OPcache on
and JIT off. The synthetic fixture has six fields, a nested brand, a singleton
price and an optional score. Results measure processing after receiving the
body and exclude query execution, transport and client overhead. Timings are
relative to full decoding plus native projection on the same machine under load.

| Hits | Raw time saved | Time saved with total and sort | Extra PHP peak bytes, full decode → raw → raw with lookups |
| ---: | ---: | ---: | ---: |
| 20 | 61.7% | 52.5% | 60,824 → 7,968 → 10,712 |
| 50 | 67.6% | 63.6% | 142,120 → 12,064 → 16,088 |
| 100 | 68.4% | 64.4% | 279,192 → 20,256 → 29,912 |
| 500 | 72.6% | 71.3% | 1,362,968 → 73,504 → 95,448 |

## Key Features

- **Typed view models** — define JSON response structures as PHP classes with typed properties
- **Automatic property binding** — `BindView` maps domain object properties to view properties via reflection
- **Collection mapping** — `IterableView` transforms arrays and iterables with typed element views
- **Null stripping** — null values are automatically excluded from serialized JSON output
- **Build-time cache warming** — pre-computed metadata and property mappings eliminate reflection overhead in production
- **Build-versioned caching** — cache files are tied to `container.build_id` for zero-downtime deployments
- **Doctrine proxy support** — transparent lazy-load initialization before property access

## Requirements

- PHP 8.5+
- Symfony 8.2 components (http-kernel, serializer, property-access, dependency-injection, config, framework-bundle)
- doctrine/common ^3.5

## Installation

```bash
composer require 'chamber-orchestra/view-bundle:8.2.5'
```

Enable the bundle in `config/bundles.php`:

```php
return [
    // ...
    ChamberOrchestra\ViewBundle\ChamberOrchestraViewBundle::class => ['all' => true],
];
```

## Quick Start

Define a view model that maps properties from a domain object:

```php
use ChamberOrchestra\ViewBundle\Attribute\BindsFrom;
use ChamberOrchestra\ViewBundle\Attribute\Type;
use ChamberOrchestra\ViewBundle\View\BindView;
use ChamberOrchestra\ViewBundle\View\IterableView;

#[BindsFrom(User::class)]
final class UserView extends BindView
{
    public string $id;
    public string $name;

    #[Type(ImageView::class)]
    public IterableView $images;

    public function __construct(User $user)
    {
        parent::__construct($user);
    }
}

final class ImageView extends BindView
{
    public string $path;
}
```

Return the view from a controller — the bundle converts it to a `JsonResponse` automatically:

```php
#[Route('/user/me', methods: ['GET'])]
final class GetMeAction
{
    public function __invoke(): UserView
    {
        return new UserView($this->getUser());
    }
}
```

`ViewSubscriber` converts any `ViewInterface` result into a `JsonResponse`. Non-view results pass through unchanged.

## View Types

| View | Purpose |
|------|---------|
| `ResponseView` | Base response with HTTP status (200) and `Content-Type: application/json` headers |
| `DataView` | Wraps any view or array under a `"data"` key |
| `BindView` | Maps matching properties from a source object using reflection |
| `IterableView` | Maps collections via a callback or view class string |
| `KeyValueView` | Produces associative array output for metadata blocks |
| `CachedView` | Descriptor pairing a source object with its view class; skips view building and serialization on a hit |
| `PrivateCachedView` | A `CachedView` scoped to the current user and request locale — private payloads get an isolated cache entry per viewing context |
| `CachedBindView` | A `BindView` with deferred binding and a source-derived signature; skips binding and serialization on a hit |

### BindView Property Binding

`BindView` uses `BindUtils` to synchronize properties between source objects and view instances. It handles:

- Built-in PHP types and custom objects
- `ViewInterface` subclasses (auto-constructed)
- `IterableView` properties with `#[Type(ViewClass::class)]` attribute for typed collections
- Skips union types and incompatible type pairs

### Cached JSON Responses

Response caching is controlled by bundle configuration (all values below are the defaults):

```yaml
# config/packages/chamber_orchestra_view.yaml
chamber_orchestra_view:
    response_cache:
        enabled: true        # master switch for all response caching
        pool: cache.app      # PSR-6 pool service id storing the JSON payloads
        default_ttl: 86400   # seconds (one day); every entry expires — null is not allowed
```

A JSON payload cache always needs an invalidation key, so views opt in by providing a **signature** — a string that changes whenever the payload would. The core building block is `SourceCacheSignatureInterface`: a static method computing the signature from the source object, so no view has to be built to answer "is this payload cached?".

```php
public static function createCacheSignature(object $source): string
{
    \assert($source instanceof User);

    return sprintf('user_%d_%d', $source->getId(), $source->getUpdatedAt()->getTimestamp());
}
```

The ways to opt in:

**1. Implement `CacheableViewInterface`** — the view declares its own signature and every controller returning it gets caching automatically:

```php
final class UserView extends BindView implements CacheableViewInterface
{
    public ?int $id = null;
    public ?string $name = null;

    public function __construct(private readonly User $user)
    {
        parent::__construct($user);
    }

    public function getCacheSignature(): string
    {
        return sprintf('user_%d_%d', $this->user->getId(), $this->user->getUpdatedAt()->getTimestamp());
    }
}
```

On a repeated request the serialization (normalize + `json_encode`) is skipped and the JSON comes from the pool. The view object itself is still constructed by the controller.

If there is no convenient entity marker to build a signature from, `AutoCacheSignatureTrait` derives it automatically from the view's values (a hash of the class name + property values):

```php
final class UserView extends BindView implements CacheableViewInterface
{
    use AutoCacheSignatureTrait;

    public ?int $id = null;
    public ?string $name = null;
}
```

Identical values hit the cache; any changed value produces a fresh payload, so stale responses are impossible by construction. Two caveats: the view's values must be deterministic for a given source state (a "now" timestamp or random value makes every signature unique and turns the cache into pure overhead), and since the values must exist before they can be hashed, the view is fully built on every request — only the serialization step is saved (~15-20% of the request pipeline for a 100-item collection; see `CachedViewBench`). When the source data offers an id + modification marker, `CachedBindView` or `CachedView` save much more.

**2. Extend `CachedBindView`** — the recommended option for `BindView`-based views. Binding is deferred until the view is actually serialized, and the signature comes from `createCacheSignature()`, so a cache hit skips both binding and serialization while the controller keeps returning the view directly:

```php
final class UserView extends CachedBindView
{
    public ?int $id = null;
    public ?string $name = null;

    public static function createCacheSignature(object $source): string
    {
        \assert($source instanceof User);

        return sprintf('user_%d_%d', $source->getId(), $source->getUpdatedAt()->getTimestamp());
    }
}

// controller — unchanged BindView ergonomics
return new UserView($user);
```

`ViewNormalizer` triggers the deferred binding on a cache miss (or whenever the view is serialized outside the cache flow, including nested in other views), so an unbound view can never leak empty payloads.

**3. Return a `CachedView`** — a descriptor pairing a source object with the view class that renders it. On a hit nothing is built; on a miss the view is created via `new UserView($user)` (or an explicit factory) when the serializer asks for it:

```php
public function show(User $user): CachedView
{
    return new CachedView($user, UserView::class);          // UserView implements SourceCacheSignatureInterface
    // or with an explicit factory / TTL:
    return new CachedView($user, UserView::class, fn (): ViewInterface => new UserView($user), ttl: 3600);
}
```

`CachedView` carries no HTTP status or headers — it always renders in the standard `DataView` envelope with a 200 response. Use `ResponseView`/`DataView` directly when a response needs custom status or headers.

**4. Return a `PrivateCachedView`** — for private payloads: responses that vary per viewing context, in the spirit of `Cache-Control: private`. The current security user's identity **and** the current request locale become part of the signature, so every user gets an isolated cache entry per locale and can never be served another user's or another locale's payload. Neither is passed around — views become context-aware through static bridges, the same pattern `BindView` uses for `BindUtils`:

```php
final class ArticleView extends View implements SourceCacheSignatureInterface
{
    use LocalisationAwareTrait;
    use SecurityAwareTrait;

    public int $id;
    public string $title;
    public bool $canEdit;

    public function __construct(Article $article)
    {
        $this->id = $article->getId();
        $this->title = $article->getTitle(self::getLocale() ?? 'en');
        $this->canEdit = self::getUserIdentifier() === $article->getAuthorIdentifier();
    }

    public static function createCacheSignature(object $source): string { /* id + updated-at */ }
}

// controller
public function show(Article $article): PrivateCachedView
{
    return new PrivateCachedView($article, ArticleView::class);
}
```

Under the hood, `SetSecuritySubscriber` injects the token storage into `SecurityBridge` and `SetLocalisationSubscriber` injects the request stack into `LocalisationBridge` on every request (mirroring `SetVersionSubscriber`/`BindUtils`); `SecurityAwareTrait` / `LocalisationAwareTrait` expose them to views as `self::getUser()`, `self::getUserIdentifier()` and `self::getLocale()`. Without `symfony/security` (or before authentication) guests share one guest entry; without a request (CLI) the locale resolves to one no-locale entry. Both are encoded as `null` in the key, so a user whose identifier is `anonymous` or a locale literally named `default` never reads them. Private entries multiply per user × locale × entity; they expire after the configured `default_ttl` (one day by default), and a shorter per-descriptor TTL is worth setting for high-cardinality endpoints. `PrivateCachedView` also works as a collection entry, exactly like `CachedView`. For custom scoping (only user, only locale, tenant id, …), put the relevant aware-traits directly into the view's `createCacheSignature()` and return a plain `CachedView`.

The bridges are safe under long-running runtimes (FrankenPHP worker mode, RoadRunner, Swoole): they hold *services* (token storage, request stack), never a resolved user or locale, and resolve at call time. Symfony resets the token storage and pops the request stack between worker requests, so nothing can leak into the next request even though the static references survive.

**5. Cache collection items with `#[Type(..., cached: true)]`** — inside an `IterableView`-typed property, each element becomes a `CachedView` descriptor and its normalized payload is cached per item:

```php
final class UserListView extends BindView
{
    #[Type(UserView::class, cached: true)]  // UserView implements SourceCacheSignatureInterface
    public ?IterableView $users = null;
}
```

Unchanged items are served from the per-item cache and only new or modified entities are bound and normalized — a page mixing cached and fresh items pays only for the fresh ones. The final `json_encode` over the assembled payload still runs per request. For personalised collection items, map elements to `PrivateCachedView` explicitly:

```php
new IterableView($articles, fn (object $a): PrivateCachedView => new PrivateCachedView($a, ArticleView::class));
```

Setting `response_cache.enabled: false` (e.g. in `config/packages/dev/`) turns all response caching into a transparent pass-through — everything is built and serialized on every request.

Whether caching pays off depends on the pool and the payload: a hit costs a pool lookup, flat in payload size, so cache large or expensive payloads — a tiny 5-property payload rebuilds faster than any out-of-process pool can answer. See the [benchmark results](#results) below for the full comparison across pools and caching modes.

### Cache keys, variation and invalidation

A cache key is a hash of structured components, never of a delimiter-joined string:

- `CachedView`: `[view class, source signature, variation]` — different view classes never share an entry, even when their `createCacheSignature()` results are equal.
- `PrivateCachedView`: `[CachedView key, user identifier or null, locale or null]`.
- Per-item (normalized) entries additionally include the serialization format and the serializer context (groups etc.). Only scalars/arrays/null in the context are keyed; a context holding an object, closure or resource is **not cached at all** (it cannot be keyed safely).

The bundle does not inspect ACL or voters. Whatever else changes the payload — a tenant, a role set, a feature flag — must be passed as the explicit `variation` argument (`new CachedView($a, ArticleView::class, variation: 'tenant:'.$tenantId)`; `PrivateCachedView` takes the same argument), or the view must not be cached. Invalidation is by signature (change the source state in `createCacheSignature()`), by TTL, or by deleting/clearing the pool entries; `ViewResponseCache::KEY_VERSION` is part of every key and is bumped when the stored format changes (all older entries are then simply orphaned and expire by TTL).

Stampede protection: when the configured pool is a Symfony cache pool (implements `Symfony\Contracts\Cache\CacheInterface`, as every `cache.app`/Redis/filesystem adapter does) a miss is computed under the pool's lock with early expiration, so concurrent requests produce the payload once. Note that Symfony disables the lock wrapper under the CLI SAPI; it is active under FPM/web SAPIs. A plain PSR-6 pool keeps the unprotected get-or-produce path.

## Architecture

### Request/Response Flow

1. **SetVersionSubscriber** (priority 256) — injects the DI-managed `BindUtils` instance into `BindView` via `BindView::setBindUtils()`
2. Controller returns a `ViewInterface` object
3. **ViewSubscriber** — detects `ViewInterface` results, wraps non-`ResponseViewInterface` in `DataView`, serializes to JSON via `ViewNormalizer`. `CachedView` results are resolved through `ViewResponseCache` first; on a hit the cached JSON is returned without building or serializing the view

### View Auto-Discovery

Views implementing `ViewInterface` are automatically tagged with `chamber_orchestra.view` via `#[AutoconfigureTag]`. The `ViewPass` compiler pass collects these classes and passes them to cache warmers for pre-computation.

## Performance Optimizations

The bundle includes a two-phase optimization strategy for production environments:

### Phase 1: Runtime Metadata Caching

- `ViewMetadataFactory` caches property metadata in memory
- `BindUtils` binds through `ReflectionProperty` objects and cached getter resolution instead of the PropertyAccessor machinery (~3.5× faster property binding)
- Doctrine proxies are initialized once per sync, not per property access
- 30-50% faster normalization on repeated calls

### Phase 2: Build-Time Cache Warming

- `ViewMetadataCacheWarmer` pre-computes view property metadata at build time
- `BindUtilsCacheWarmer` pre-computes property mappings (uses `#[BindsFrom]` for targeted source classes, falls back to N² pairs). `#[BindsFrom]` is the warm-up mechanism: declare the source classes there so only those pairs are warmed

- Generated opcache-optimized PHP files stored in `kernel.share_dir`
- Cache files are versioned with `container.build_id` for safe deployments
- 60-80% reduction in reflection overhead on production requests
- Automatic fallback to reflection when warmed cache is unavailable

For applications with many Views, opt in to warming only explicitly declared bindings:

```yaml
# config/packages/chamber_orchestra_view.yaml
chamber_orchestra_view:
    bind_cache_warmup: declared
```

The default is `all`, preserving the existing View-to-View fallback. In `declared` mode,
only `#[BindsFrom(Source::class)]` pairs are warmed; unannotated Views produce no binding
entries. This controls warmup work, not which sources may be bound: an undeclared pair
is still resolved through reflection on first use and then cached in memory. You can
therefore enable the mode before annotating every View, then add repeatable `#[BindsFrom]`
attributes to frequently used bindings. Without any attributes, the binding cache file
is empty and runtime binding still works. Serialization metadata is warmed for all
Views in both modes.

Both warmers receive the same sorted, deduplicated class list collected from the existing
service resources and `chamber_orchestra.view` tags. Path exclusions remain in effect;
this is not a scan of every class implementing `ViewInterface`. The discovery resources
track added/removed files, and the container also tracks complete View and declared source
class files (including their parents and traits). In debug mode those changes invalidate
the container. On production deploys, clear and warm the cache and restart long-running
workers after changing View schemas, source classes or declarations. Cache filenames use
the container build ID; each metadata factory keeps its own loaded file, so another
container/build in the same PHP process cannot supply its metadata. Binding warmup is
optional: do not pass `--no-optional-warmers` if you want it to run.

Measure the warmup trade-off on the same synthetic class list with:

```console
php benchmark/BindWarmupProfile.php 100 7
```

The profile compares the legacy `all` mode with `declared`, reports mapping counts,
file size and median warmup time, and removes its temporary files. It measures this
configuration choice, not a Symfony version upgrade or end-to-end request latency.

### Cache Configuration

`BindUtils` is registered as a DI service with `$buildId`, `$debug`, and `$shareDir` constructor arguments. When `APP_DEBUG=false`, property accessor caching is enabled with a 24-hour lifetime. `SetVersionSubscriber` injects the configured instance into `BindView` on each request.

**Warm the cache in production:**

```bash
bin/console cache:warmup --env=prod
```

This generates build-versioned files in the shared cache directory:
- View property metadata (nullability, defaults, types)
- View-to-view property mappings for `BindUtils`

`bind_cache_warmup`, `response_cache.enabled` and `response_cache.pool` also accept
environment variables. Their values are resolved during container compilation because
they select build-time behavior or a service reference. Rebuild the container when
changing these values:

```yaml
chamber_orchestra_view:
    bind_cache_warmup: '%env(VIEW_BIND_CACHE_WARMUP)%'
    response_cache:
        enabled: '%env(bool:VIEW_RESPONSE_CACHE_ENABLED)%'
        pool: '%env(VIEW_RESPONSE_CACHE_POOL)%'
```

### Response-Level JSON Caching

Signature-based caching (see above) short-circuits the pipeline for payloads whose state is identifiable: `CacheableViewInterface` skips normalization and `json_encode`; `CachedBindView` and `CachedView` additionally skip property binding / view construction. `ViewResponseCache` stores the final JSON string in the configured PSR-6 pool (`response_cache.pool`, default `cache.app`); when disabled or without a pool it degrades to a transparent pass-through.

When a Symfony cache reports a failed save or a PSR-6 pool returns false from save(), the caller still receives the computed payload. If a logger is available, the cache emits at most one warning per minute per service instance, without keys, signatures or payloads.

## Benchmarks

PHPBench benchmarks are included to measure serialization performance and cache impact. PHPBench is not a Composer dependency (it requires the abandoned `doctrine/annotations`); `bin/phpbench` runs a pinned, sha256-verified PHAR built by `tools/phpbench/build.sh` in the Chamber Orchestra monorepo (override the location with `PHPBENCH_PHAR`). Run from the bundle root:

```bash
composer bench                               # Run all benchmarks
bin/phpbench run --report=default            # Run with default report
```

Benchmark classes: `BindUtilsBench`, `CacheWarmupBench`, `NormalizationBench`, `CachedViewBench`.

An optional Redis benchmark (`CachedViewRedisProfile`) is excluded from the default run and requires a reachable Redis server (`redis://127.0.0.1:6379` by default, override via `CACHED_VIEW_BENCH_REDIS_DSN`):

```bash
bin/phpbench run benchmark/CachedViewRedisProfile.php --report=aggregate
```

### Choosing a list response

Keep the normal View path for custom normalizers, computed fields or per-item
access checks. For a flat read model, select only the public columns and use
[JsonRowProjection](src/Serializer/JsonRowProjection.php). An ORM scalar
projection keeps the query in Doctrine. Direct PDO requires the application
to enforce the same permissions and filters in SQL.

In a separate SQLite in-memory test on PHP 8.6 with Doctrine ORM 3.8 and
the 0.4.0alpha4 module, scalar DQL arrays reduced median PHP CPU time by
61.3% and extra peak memory by 60.0% compared with full entities. Against
`SELECT NEW` DTOs, CPU time fell 25.6% but peak memory rose 64.5%. These
12 workloads used 128–2,048 rows. Benchmark your current hydration mode.

On PHP 8.6.0, macOS ARM64 and local PostgreSQL 18.7, the development
`chamger_orchestra_view` 0.4.0alpha5 path was compared with DBAL
`fetchAllAssociative()` plus `response()` on the same build. Both paths ran
the parameterized query and built a Symfony JsonResponse. Each row below
shows the median change across four text profiles and two projection widths
(4 and 12 columns), with 20 trials per case.

| Rows | Elapsed time | PHP CPU time | Extra PHP peak memory |
| ---: | ---: | ---: | ---: |
| 20 | −9.2% | −15.6% | −56.1% |
| 50 | −7.2% | −14.6% | −69.0% |
| 100 | −7.0% | −12.9% | −73.5% |

These are common page sizes. Larger results also work without an explicit
`maxRows`. The peak excludes external driver buffers and database memory.
A separate FrankenPHP test with SQLite showed mixed HTTP latency changes.
Measure client latency independently before switching an endpoint.

### Choosing the cache by View build cost

`php benchmark/CachedViewCostProfile.php [requests] [redis-dsn]` prints, for ArrayAdapter / filesystem / Redis, a 5-field payload vs a 100-element collection, cold vs warm, and "no cache" vs `AutoCacheSignatureTrait` vs a key from the source version: View builds per request (exact), serializations per request, hit ratio, p50/p95 in microseconds (wall-clock, noisy). Exact counts (identical on every adapter): 5 fields: 1 build per request for none/auto, 0 on a version-keyed hit; 100 items: 100 builds for none/auto on every request (a hit only skips the serialization), 0 on a version-keyed hit. The JSON is byte-identical across strategies.

Rule of thumb: `AutoCacheSignatureTrait` builds the view before the key exists, so it saves at most the serialization (for a collection roughly nothing: hashing 100 built views costs about as much as encoding them). It pays off only if the view is cheap to build. If building is the expensive part (large collections, `BindView` over many sources), key by a source version through `CachedView` / `CachedBindView` so a hit builds nothing. This requires a version that reflects membership, order and element changes (for example max `updatedAt` plus count plus an id hash); if the source has none, prefer per-item `CachedView` entries. Redis/filesystem add a fixed network/IO cost per lookup, so a 5-field payload is not worth caching out of process.

### Results

Reference numbers from an Apple Silicon workstation (PHP 8.5 CLI, `--php-disable-ini`, so no opcache/xdebug — treat them as relative comparisons, not absolutes).

**Property binding** (`BindUtilsBench`, 5-property `BindView` per construction):

| Scenario | Time |
|---|---|
| Bind from public-property source | 4.3μs |
| Bind from private properties + getters (Doctrine style) | 4.4μs |
| Bind from private properties without getters | 4.8μs |
| All target properties already populated (skip path) | 1.4μs |

**Normalization** (`NormalizationBench`):

| Scenario | Time |
|---|---|
| Normalize 3-property view | 0.7μs |
| Normalize 10-property view | 1.8μs |
| Serialize (normalize + `json_encode`) 3-property view | 1.3μs |
| Serialize 10-property view | 2.5μs |

**Response caching** (`CachedViewBench` / `CachedViewRedisProfile`) — small payload is a 5-property view, large is a 100-item collection bound via `#[Type]`:

| Scenario | Small payload | 100-item collection |
|---|---|---|
| Full pipeline, no cache | 6.8μs | 544μs |
| `CachedView` / `CachedBindView` hit, in-memory pool | 0.8μs | 0.6μs |
| `PrivateCachedView` hit (user + locale scoped), in-memory pool | 1.1μs | 1.2μs |
| `CachedView` / `CachedBindView` hit, filesystem pool | 16.4μs | 17.3μs |
| `PrivateCachedView` hit, filesystem pool | 17.0μs | 18.4μs |
| `CachedView` hit, Redis pool (loopback) | 41.7μs | 43.1μs |
| Per-item cache only (`#[Type(cached: true)]`), in-memory pool | — | 116μs |
| `AutoCacheSignatureTrait` hit (view still built), in-memory pool | — | 452μs |

Takeaways: a cache hit costs the pool lookup, flat in payload size, so caching wins once building + serializing exceeds it — dramatically for collections (~900× in-memory, ~30× filesystem, ~13× Redis on loopback), while a tiny payload rebuilds faster (6.8μs) than any out-of-process pool answers. `PrivateCachedView` adds ~0.3μs over `CachedView` for resolving the user and locale from the bridges. Per-item caching keeps item-level invalidation at a middle-ground cost, and value-hash signatures (`AutoCacheSignatureTrait`) only save the serialization slice since the view must be built to be hashed.

## Development

```bash
composer install          # Install dependencies
composer test             # Run all tests (172 tests, 543 assertions)
./bin/phpunit             # Run tests directly
./bin/phpunit --filter X  # Run specific test class or method
```

## License

MIT
