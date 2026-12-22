# chamger_orchestra_view

An optional, experimental PHP 8.6 extension for ViewBundle. Normal Composer installs
use the PHP implementation. Loading the extension opts a process into native
binding. Version 0.2.0 replaces the experimental `chamber_view` module.
Replace the old extension directive when upgrading. The Symfony extension alias
remains `chamber_orchestra_view`. The JSON path requires an explicit opt-in.

## Build and test

Use the phpize, php-config and PHP CLI from the same PHP 8.6 installation.
A C compiler, make and autoconf are required. From the root of a checkout with
dev dependencies installed, build outside the source tree.

```sh
build=$(mktemp -d)
cp -R ext/chamger_orchestra_view/. "$build/"
(
    cd "$build" || exit 1
    phpize &&
    ./configure --enable-chamger_orchestra_view --with-php-config="$(command -v php-config)" &&
    make -j2 &&
    NO_INTERACTION=1 REPORT_EXIT_STATUS=1 make test TESTS=tests
)
php -d "extension=$build/modules/chamger_orchestra_view.so" --ri chamger_orchestra_view
php -d "extension=$build/modules/chamger_orchestra_view.so" vendor/bin/phpunit
php vendor/bin/phpunit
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
  views, custom normalizable or response rows, hooks, nested data and unsupported
  values use the regular path. Invalid UTF-8 and non-finite numbers are left
  to the serializer's normal error handling. Empty lists use Symfony as well.

For benchmarking, separate binding, normalization, JSON and the full response.
Compare with and without JIT. The module is experimental and optional.
