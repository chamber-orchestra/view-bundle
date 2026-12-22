# chamber_view

An optional, experimental PHP 8.6 extension for ViewBundle. Normal Composer installs
use the PHP implementation. Loading the extension opts a process into native
binding. It does not add a serializer or change the JSON format.

## Build and test

Use the phpize, php-config and PHP CLI from the same PHP 8.6 installation.
A C compiler, make and autoconf are required. From the root of a checkout with
dev dependencies installed, build outside the source tree.

```sh
build=$(mktemp -d)
cp -R ext/chamber_view/. "$build/"
(
    cd "$build" || exit 1
    phpize &&
    ./configure --enable-chamber_view --with-php-config="$(command -v php-config)" &&
    make -j2 &&
    NO_INTERACTION=1 REPORT_EXIT_STATUS=1 make test TESTS=tests
)
php -d "extension=$build/modules/chamber_view.so" --ri chamber_view
php -d "extension=$build/modules/chamber_view.so" vendor/bin/phpunit
php vendor/bin/phpunit
```

The CLI flag applies only to the selected process. Omit it to compare the
fallback. Never load a module built for a different PHP module API, architecture
or thread-safety mode. Use an isolated worker pool to compare representative
payloads, tail latency, memory and restarts before considering a deployment.

## Scope

`BindUtils` still defines field selection, cache eviction, existing-value
precedence and conversions. It sends a list of at most 128 selected names to
the internal helper `chamber_view_try_bind`. The helper checks ordinary declared
public typed slots on both instances and rejects incompatible values before any
write. It uses Zend property writes for null, boolean, integer, float, string
and array values. The PHP loop handles unsupported pairs such as getters,
hooks, Doctrine proxies, readonly targets, private fields, type coercion and
nested views. A failed write propagates the exception without a second pass.

The extension keeps no persistent class or object pointers. Its main benefit
is repeated binding of the same class pair. Account for initial metadata
resolution on the first row. A response served from the cache already skips
binding. Serializer normalizers and JSON encoding still run in Symfony and PHP.
