# Building and distributing chamger_orchestra_view

This directory is the standalone extension root. Run the commands here with
matching PHP 8.5 or 8.6 CLI, phpize and php-config binaries, a compiler, make and
autoconf. The package name is `chamber-orchestra/chamger-orchestra-view`.
The PHP module name is `chamger_orchestra_view`. Keep the spelling in both
names when loading or checking the module.

## Local PIE installation

Install [PIE](https://php.github.io/pie/) and run the following from a
clean copy of this directory in a dedicated PHP 8.5 or 8.6 environment. The install
command can update PHP configuration. Pass `--skip-enable-extension` to leave
the PHP configuration unchanged.

```sh
composer validate --strict
pie install
php --ri chamger_orchestra_view
```

See [README.md](README.md) for the manual build and application opt-in.

## Local PECL archive

[PECL no longer accepts new extensions](https://pecl.php.net/account-request.php).
The PECL channel in package.xml identifies the archive format for the legacy
client. It does not indicate a listing. The local manifest uses the
maintainer's GitHub handle and GitHub noreply address in the required user
and email fields. This handle does not identify a registered PECL account. For support, use the
[issue tracker](https://github.com/chamber-orchestra/chamger-orchestra-view/issues).
Build in a clean copy of this directory and share the resulting source archive
together with its SHA-256 digest.

```sh
pecl package-validate package.xml
pecl package package.xml
```

To install a verified local archive in a dedicated PHP 8.5 or 8.6 environment, run
`pecl install --offline ./chamger_orchestra_view-0.4.0alpha6.tgz`. Enable the
module only once. Check the PHP module version before starting workers.

## PIE distribution

Publish the extension directory as the root of a separate source repository.
The Symfony bundle uses its own Composer name and package type. The standalone
repository must contain this composer.json, the license, build files, tests
and sources. Keep version numbers in the C module, package.xml and release tag
in sync. Test both NTS and ZTS builds and review the files included in the
release. No Windows binaries are provided.

The [published 0.3.0 release](https://packagist.org/packages/chamber-orchestra/chamger-orchestra-view)
targets PHP 8.6. For PHP 8.5 build this development checkout (0.4.0alpha6)
locally. Use a separate build directory and matching phpize and php-config
for each PHP version. A binary from the 8.6 build cannot be reused on 8.5.
For future releases, follow the [PIE maintainer guide](https://github.com/php/pie/blob/main/docs/extension-maintainers.md).
