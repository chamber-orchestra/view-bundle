# chamger_orchestra_view 0.4.0alpha6

An optional, experimental PHP 8.5 and 8.6 extension for ViewBundle. Normal Composer installs
use the PHP implementation. Loading the extension opts a process into native
binding. This replaces the experimental `chamber_view` module.
Replace the old extension directive when upgrading. The Symfony extension alias
remains `chamber_orchestra_view`. The JSON path requires an explicit opt-in.

See [Distribution and installation](PACKAGING.md) for PIE and local PECL
installation. The standalone package name is `chamber-orchestra/chamger-orchestra-view`.
Use the [ViewBundle](https://github.com/chamber-orchestra/view-bundle)
integration matching this release. Exported functions require trusted mapping
metadata and are internal to the integration.

## Development version

Starting with 0.4.0alpha6 the same sources build against PHP 8.5 and 8.6.
Compile a separate module for each PHP module API, architecture and thread
safety mode (NTS or ZTS). The build selects the matching JSON error state at
compile time. Both versions support binding, projection and stream fragments.
Direct PDO reads require PHP 8.5.12 or later with PDO headers. On 8.5.0–8.5.11
the bundle reads rows in PHP and can still encode each batch in C.

This checkout adds native stream fragments. On PHP 8.6 the published 0.3.0 module
remains compatible and uses the PHP framing path. For the development build, compile
these sources locally. No FFI is required.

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
    NO_INTERACTION=1 REPORT_EXIT_STATUS=1 make test TESTS=tests
)
php -d "extension=$build/modules/chamger_orchestra_view.so" --ri chamger_orchestra_view
```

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
The extension stores no class or instance pointers between calls.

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
Compare with and without JIT. The module is experimental and optional.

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
