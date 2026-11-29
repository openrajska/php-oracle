---
status: accepted
---

# Packages are named after `oracledb` and ship from read-only splits as pre-built binaries

The packages follow the naming of Oracle's own drivers (`python-oracledb`,
`rust-oracledb`): Core is `openrajska/php-oracledb`, the Extension is
`openrajska/php-oracledb-ext` and the Laravel adapter is
`openrajska/laravel-oracledb`, each in a folder of the same name under
`packages/`. The namespace is `Rajska\Oracle\Database\` (the adapter's is
`Rajska\Oracle\Database\Laravel\`), which leaves `Rajska\Oracle\` room for
other Oracle products. The monorepo stays `openrajska/php-oracle` and the
extension's name stays `oracledb`. Packagist reads only a repository's root, so
each package is published from a read-only split repository, cut with
`git subtree split`, with issues and pull requests turned off. The Extension
installs through PIE with `pre-packaged-binary` as its only download method,
because the user never compiles anything (ADR 0002, driver 1). Its binaries are
assets of releases in the Extension's split repository. A release starts as a
draft that targets the split commit, gets every asset, and only then is
published, so its tag never exists without binaries. Releases are immutable and
every asset carries a build provenance attestation.

## Versioning

- **Packages version independently.** The Extension is released before the
  Core release that raises its minimum, and the adapter follows Laravel. So
  monorepo tags carry the package as a prefix (`php-oracledb-ext-v0.1.0`,
  `php-oracledb-v0.1.0`, `laravel-oracledb-v12.0.0`) and become `v<version>` in
  the split repository, which is the tag Packagist and PIE read.
- **The adapter's major is Laravel's major**, as yajra/laravel-oci8 does: 12.x
  for Laravel 12, 13.x for Laravel 13. A breaking change in the adapter waits
  for the next Laravel major. A breaking change in Core (still 0.x) is an
  adapter minor that raises its Core constraint.

## Considered options

- **Keep the `php-oracle` names**: rejected so the packages read as a sibling
  of Oracle's driver family. The cost is that `php-oracledb` can pass for an
  official package, so every README and split description says the project is
  community-run and not affiliated with Oracle.
- **One tag for every package, as Laravel, Filament and Flow do**: rejected,
  since those projects release all packages together and ours must not.
- **Fall back to compiling (`composer-default`), as flow-php/arrow-ext does**:
  rejected by ADR 0002's driver 1.
- **Build the binaries in the split repository after the tag arrives, as
  arrow-ext does**: rejected, because Packagist sees the tag for the whole
  build before any binary exists.
- **splitsh-lite, as Laravel does**: not needed at this size. `git subtree
  split` gives the same history with nothing to build.

## Consequences

- A package name on Packagist is permanent: renaming again means abandoning a
  package.
- A platform with no matching asset (Windows, macOS Intel, a glibc older than
  the build's) gets an error from PIE, never a source build.
- A wrong asset cannot be replaced: it takes a new patch release.
- The split repositories take no contributions; everything goes through the
  monorepo.
- A token stored in the monorepo writes to the split repositories. When it
  expires, splits and releases stop until it is renewed.
