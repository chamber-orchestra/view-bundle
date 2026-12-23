# chamger_orchestra_view

Optional PHP extension for [ViewBundle](https://github.com/chamber-orchestra/view-bundle/tree/8.2).
It accelerates binding, projection, flat rows and streaming JSON on PHP 8.5 and 8.6.
The bundle also works without the module. Loading the module enables eligible
bindings. Direct JSON for View objects requires an explicit opt-in.

## Installation

Use stable PIE release 0.5.0 with ViewBundle 8.2.4 or later for Elasticsearch projection.
Install the bundle with Composer in the application and the extension with PIE
in each target runtime.

```sh
composer require 'chamber-orchestra/view-bundle:^8.2.4'
```

### Install with PIE

Install [PIE](https://php.github.io/pie/) and the development tools for the target PHP installation
(`phpize`, `php-config`, a C compiler, make, autoconf, libtool and unzip). Run these commands in the
same environment as the PHP process that serves the application.

```sh
php -v
php-config --version
pie install chamber-orchestra/chamger-orchestra-view:0.5.0
php --ri chamger_orchestra_view
php -r 'echo phpversion("chamger_orchestra_view") ?: "not loaded", PHP_EOL;'
```

The last command should print `0.5.0`. The spelling **chamger** is intentional
in the [PIE package](https://packagist.org/packages/chamber-orchestra/chamger-orchestra-view)
and the PHP module. The Symfony configuration key remains `chamber_orchestra_view`.

Build separately for each PHP version, CPU architecture and thread safety mode.
If you manage INI files yourself, add `--skip-enable-extension` to the PIE install
command and enable `extension=chamger_orchestra_view.so` once in the target PHP
configuration. Check `php --ini` for the CLI configuration. PHP-FPM may use a
different configuration directory. Reload PHP-FPM and restart long-running workers
after installing or upgrading. Verify the module version in the serving process too.

For a source build, see [Build and test](#build-and-test). For the local
PECL archive and release process, see [Packaging](PACKAGING.md).
Replace any legacy `chamber_view` directive. The exported functions expect
trusted mapping metadata and are internal to the ViewBundle integration.

## Compatibility

Direct PDO reads require PHP 8.5.12 or later and PDO headers at build time.
On 8.5.0–8.5.11 the bundle reads rows in PHP and can still encode each batch in C.
Version 0.3.0 remains compatible with PHP 8.6 and uses PHP for stream framing.
No FFI is required.

For the bundle's fixed JSON_HEX flags, scalar encoding writes integers, booleans
and eligible UTF-8 strings of up to 4096 bytes directly into the response buffer.
The encoder checks canonical UTF-8, rejects surrogate code points and emits
surrogate pairs for supplementary characters. It commits the string length only
after validation. It may reserve up to 24 KiB plus two quotes beyond the current
output length to avoid a second pass. Invalid UTF-8, longer strings and floats go
through ext/json. This optimization does not change serializer flags.

AArch64 builds with NEON scan printable ASCII up to 256 bytes in 16-byte blocks.
On little-endian AArch64, a second scan can copy spans of ASCII with up to 32
escapes for strings of 64 to 4096 bytes. Compile with VIEW_NO_NEON to test the
portable implementation.

Direct mapping and streaming share a four-entry FIFO cache per PHP request.
Each entry holds metadata for at most 128 fields with up to 4096 bytes of
encoded keys. Class identity, field order, actual value types and object
eligibility are checked on every call. An unsupported value still declines
the entire operation. The cache holds no source instances or response data.
Entries are released at PHP request shutdown. A long-running worker can serve
multiple HTTP requests during that lifetime. No pointer crosses the PHP
request boundary. A one-off mapping pays the initial preparation cost.

## Flat row encoding

The internal chamger_orchestra_view_try_rows function accepts a non-empty batch,
a schema of up to 128 exact scalar types, the row format and two framing flags.
The bundle checks numeric column metadata against the ordered aliases. Named
rows use exact keys. The native encoder rejects mismatches, references and
invalid values before returning any fragment. PHP handles declined batches and
reports errors. No cursor, database connection or row survives the call.

## Elasticsearch search pages

See the [ViewBundle examples](https://github.com/chamber-orchestra/view-bundle/tree/8.2#elasticsearch-search-pages). Pass the full search response from
`$client->search($params)->asString()` to `JsonRowProjection::elasticsearchResponse($raw, $paths)`.
For totals, facets or cursors, wrap the string in `new ElasticsearchPage($raw)`
from `ChamberOrchestra\ViewBundle\Serializer`. Project first, then use
`$page->get(['hits', 'total'])` or `$page->get(['aggregations'])`. Integer
hit indexes allow selective decoding of a single document, including its
`sort` tuple. `$page->all()` decodes the complete page. Only declared fields
are emitted. Always authorize the query in the calling application.

The private `chamger_orchestra_view_try_elasticsearch_json` helper scans raw
JSON in one pass and returns the encoded body and list boundaries, optionally
with document offsets. It validates ignored values, limits native nesting to
32 levels and uses at most 256 plan nodes and 128 fields. Escaped string
tokens use ext/json. Unsupported inputs discard the buffer and fall back
to the bundle. `chamger_orchestra_view_try_elasticsearch` handles decoded
hits. Both paths preserve JSON error state. No client dependency or FFI
is required. Module 0.4.0 uses the bundle's PHP selection path.

### Cursor pages in 0.6.0dev

Build this checkout to test the optional page helper. The released 0.5.0
module continues to support regular projections. The private
`chamger_orchestra_view_try_elasticsearch_page` entry point accepts the
original JSON, field schema, validated selectors, a positive limit and a
reverse flag. It validates the document while projecting at most the limit
of visible hits. One additional hit may be used to detect the next page.
For backward navigation the helper restores display order in the output.

The result contains the projected JSON, the start and length of the original
hit array, the flat offset and length pairs for all hits, then the exact JSON
sort arrays for the first hit, last visible hit and extra hit in incoming order.
A missing tuple is null. Decode sort arrays with `JSON_BIGINT_AS_STRING` to
preserve unsigned integer keys. Never send the index, cursors or original
response to a client as part of the projection. Only the schema-selected
JSON body is intended for display.

Unsupported shapes, incomplete responses and more than one extra hit return
null. Callers must validate the response on the fallback path as well.
Use the bundle API to handle fallback, check tuple arity and sign cursors.

## PDO pages

ViewBundle's `JsonRowProjection::pdoResponse()` reads the full result by default
and closes the cursor. The caller can set an explicit `maxRows` guard.
The native encoder reads the ordered aliases from
PDO's statement metadata, calls `fetch(PDO::FETCH_LAZY)` and accesses scalar
columns through the PDORow dimension handler. It appends to a single JSON
buffer without retaining a PHP array for each row. The SQL query still needs
a LIMIT and the driver may buffer results.

The fast path requires a standard PDOStatement, available metadata, no bound
output columns and up to 128 projected fields. Unsupported statements fall
back before the first fetch. Once reading starts, errors propagate without a
retry. Builds without PDO headers or compiled with `-DVIEW_NO_PDO` use PHP
for cursor handling. The extension does not call private driver methods.

## Build and test

Use the phpize, php-config and PHP CLI from the same PHP 8.5 or 8.6 installation.
A C compiler, make and autoconf are required. From the extension root (in ViewBundle, change to
`ext/chamger_orchestra_view` first), build outside the source tree.

```sh
build=$(mktemp -d)
cp -R *.c *.h config.m4 tests "$build/"
(
    cd "$build" || exit 1
    phpize &&
    ./configure --enable-chamger_orchestra_view --with-php-config="$(command -v php-config)" &&
    make -j2 &&
    NO_INTERACTION=1 REPORT_EXIT_STATUS=1 php run-tests.php -p "$(command -v php)" -d "extension=$PWD/modules/chamger_orchestra_view.so" tests
)
php -d "extension=$build/modules/chamger_orchestra_view.so" --ri chamger_orchestra_view
```

Check that all 20 tests pass with no skips. The PDO test needs PDO SQLite enabled in the CLI.
The CLI flag applies only to the selected process. Omit it to compare the
fallback. Never load a module built for a different PHP module API, architecture
or thread-safety mode. Use an isolated worker pool to compare representative
payloads, tail latency, memory and restarts before considering a deployment.

## Scope

`BindUtils` still defines field selection, cache eviction, existing-value
precedence and conversions. It sends a list of at most 128 selected names to
the internal helper `chamger_orchestra_view_try_bind`. The helper checks ordinary declared
public typed slots on both instances and rejects incompatible values before any
write. It uses Zend property writes for null, boolean, integer, float, string
and array values. The PHP loop handles unsupported pairs such as getters,
hooks, Doctrine proxies, readonly targets, private fields, type coercion and
nested views. A failed write propagates the exception without a second pass.

For a class-mapped `IterableView` with at least two array entries, PHP binds
the first row normally. When all sources have the same class and the View
inherits the original `BindView` constructor, the C helper reuses property
offsets to construct the remaining rows. A custom constructor, destructor,
lazy object, reference or incompatible field causes a fallback. Partial lists
are discarded. Generators and callable mappings keep their normal semantics.
The batch binder retains no source or target instances after the call.

## Scalar projection and HTTP responses

```php
use ChamberOrchestra\ViewBundle\View\BindView;
use ChamberOrchestra\ViewBundle\View\IterableView;
use ChamberOrchestra\ViewBundle\View\NativeScalarViewInterface;

final class ProductView extends BindView implements NativeScalarViewInterface
{
    public int $id;
    public ?string $title = null;
}

// Return from a controller, given an array of products.
return new IterableView($products, ProductView::class);
```

The marker promises that the bundle's default public-field representation is
safe. It also applies to subclasses. Prefer final classes. **Do not use this
marker when redaction, authorization, groups, custom normalizers, encoders
or serializer defaults change the output.** The HTTP shortcut bypasses those
services. Views without this marker retain the standard serializer.

* `ViewNormalizer` can project a marked object for JSON with an empty context.
  For an explicit batch use the autowired
  `ChamberOrchestra\ViewBundle\Serializer\NativeProjection` service and call
  `$projection->tryNormalize($list) ?? $serializer->normalize($list, 'json')`.
* `ViewSubscriber` tries direct encoding only for an exact `DataView` around a
  marked object or an exact `IterableView` containing a dense, homogeneous list
  of marked objects. The subscriber wraps ordinary controller results. The C
  helper writes the data envelope in one buffer, using PHP's JSON implementation
  for keys and values with JsonResponse's default flags. Status and headers
  remain under Symfony's control.
* Only declared public typed slots selected by View metadata are read. Nulls
  are omitted, field order is retained and an empty row becomes `[]`. Cacheable
  views, custom normalizable or response rows, hooks, arbitrary arrays and unsupported
  values use the regular path. Invalid UTF-8 and non-finite numbers are left
  to the serializer's normal error handling. Empty lists use Symfony as well.

For benchmarking, separate binding, normalization, JSON and the full response.
Compare with and without JIT. Measure with and without the module under the same workload.

## Projected collections and nested views

In a compatible ViewBundle controller, return
`new ProjectedCollection($products, ProductView::class)` from the bundle's
`View` namespace. Keep sources stable until serialization. For eligible flat
rows the module reads selected source slots and writes JSON directly without
constructing any item Views. The exact field list must match the binding plan.
Defaults and order are preserved. A getter, custom constructor, incompatible
value or mixed source list triggers the usual binding and serializer path.
The previous `IterableView` API continues to work.

Already constructed marked Views may contain typed children with the same
opt-in. Each nested object must match the exact planned class. The maximum
depth is eight child levels, with up to 128 fields per object and 1,024
fields across the plan. Unsupported plans fall back to PHP. Rebuild the
Symfony cache after model changes.

For large iterables inject the bundle's `Serializer\JsonCollectionStream` and
return `$stream->response($products, ProductView::class, 256)` to encode
bounded batches. The source should yield independent stable objects. Once
output starts a later failure may leave a truncated response. Keep the
buffered path when the whole response must be validated before sending.
