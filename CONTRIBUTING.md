# Contributing

Thanks for your interest in the OpenRajska Oracle ecosystem for PHP. This
document describes how to commit to this repository. Every contributor follows
it, human or AI.

## Commit messages

This repository follows [Conventional Commits 1.0.0](https://www.conventionalcommits.org/en/v1.0.0/).
Commit messages are written in **English**.

```
<type>(<scope>)!: <description>

[optional body]

[optional footer(s)]
```

### Header

The header is the first line. It takes the form `<type>(<scope>)!: <description>`.

- **type** is required and comes from the list [below](#types).
- **scope** is optional and comes from the list [below](#scopes). Omit it when
  the change spans several areas.
- **`!`** is optional. Use it only for breaking changes (see
  [Breaking changes](#breaking-changes)).
- **description** is required:
  - imperative mood ("add", not "added" or "adds");
  - starts in lowercase;
  - no trailing period;
  - the whole header is at most 72 characters.

### Types

| Type       | Use it for                                                        | SemVer |
|------------|-------------------------------------------------------------------|--------|
| `feat`     | A new user-facing capability                                      | minor  |
| `fix`      | A bug fix                                                         | patch  |
| `perf`     | A change that improves performance without changing behavior      | patch  |
| `refactor` | A code change that neither fixes a bug nor adds a feature         | —      |
| `docs`     | Documentation only (README, docs/, doc comments)                  | —      |
| `test`     | Adding or fixing tests, conformance suites or benchmarks          | —      |
| `build`    | Build system, packaging, dependencies, Dockerfiles, PIE metadata  | —      |
| `ci`       | CI configuration and scripts                                      | —      |
| `style`    | Formatting only (whitespace, rustfmt, Pint); no logic             | —      |
| `chore`    | Maintenance that fits none of the above                           | —      |
| `revert`   | Reverting a previous commit                                       | —      |

### Scopes

Scopes follow the monorepo layout. When a new package or top-level area appears,
add its scope here first.

| Scope      | Area                                                                    |
|------------|-------------------------------------------------------------------------|
| `core`     | `packages/php-oracledb`: the `openrajska/php-oracledb` contract and API |
| `ext`      | `packages/php-oracledb-ext`: the Rust extension (`oracledb`)            |
| `laravel`  | `packages/laravel-oracledb`: the Laravel adapter                        |
| `spike`    | `spikes/`: throwaway experiments                                        |
| `fixtures` | `fixtures/`: TLS certificates and listeners for the tests               |
| `ddev`     | `.ddev/`: the local development environment                             |
| `docs`     | `docs/`: research, ADRs and guides                                      |
| `ci`       | `.github/`: workflows and automation                                    |

`ci` is both a type and a scope. Use the `ci` type for CI changes, and use the
`ci` scope only with another type, for example `fix(ci): …` when a workflow
breaks.

### Body

- Separate it from the header with one blank line.
- Explain **what** changed and **why**, not how (the diff shows how).
- Wrap lines at 72 characters.

### Footers

Footers follow the [git trailer](https://git-scm.com/docs/git-interpret-trailers)
format, `Token: value`. Common footers:

- `Refs: #123` or `Closes: #123`
- `Co-Authored-By: Name <email>`
- `BREAKING CHANGE: <what breaks and how to migrate>`

### Breaking changes

Mark a breaking change with `!` in the header, a `BREAKING CHANGE:` footer, or
both. Both is preferred, because the footer is where the migration instructions
go.

```
feat(core)!: return lazy cursors from Driver::query

BREAKING CHANGE: Driver::query() now returns a Cursor instead of an array.
Call ->toArray() on the result to keep the previous behavior.
```

### Reverts

```
revert: feat(core): add implicit results support

This reverts commit 1a2b3c4.
```

### Merge commits

A merge commit that integrates one branch into another (a ticket branch
into its integration branch, or the integration branch back into a ticket
branch to bring it up to date) keeps the message git writes by default,
`Merge branch '…' into …` or `Merge remote-tracking branch '…' into …`.
It is exempt from the type and the 72-character rules above. Never rewrite
history to change one.

### Examples

```
feat(core): add named-notation call builder for procedures
fix(ext): release statement handle when fetch is interrupted
perf(ext): convert NUMBER columns to int without string round-trip
test(fixtures): regenerate the TLS test certificates
build(ddev): pin Rust toolchain to 1.100.0
docs: record ADR for choosing the Rust thin backend
chore(spike): drop smoke tests superseded by the probe
```

### Rules of thumb

- Each commit holds one logical change. If the description needs "and", consider
  splitting the commit.
- Each commit should leave the repository in a working state.
- Don't mix formatting changes with logic changes. Use a separate `style` commit.

## Development environment

Everything runs inside [ddev](https://ddev.com). Nothing besides ddev and Docker
is required on the host.

```bash
ddev start                     # PHP 8.4 web container + Oracle 26ai Free
ddev cargo build               # cargo inside the web container (from any directory)
ddev exec -s oracle sqlplus system/oracle@localhost/FREEPDB1
```

The Oracle database is ephemeral. `ddev restart` gives you a clean database.

### Running the suites

The suites need nothing installed beforehand. Each test process creates its
own schema through the admin user (`test`, or `test_<TEST_TOKEN>` under
`--parallel`). Before each test file the schema is emptied
(`tests/RefreshDatabase.php`, like Laravel's `migrate:fresh`), and the file
creates the tables, types and PL/SQL it uses through `schema()->run()`
(`tests/Pest.php`). From the repository root:

```bash
# The Extension's suite
(cd packages/php-oracledb-ext && ddev cargo nextest run --locked)

# The Extension's PHPTs, with the Extension built (php-dev's run-tests.php
# writes next to itself, so it runs from a copy)
ddev exec -d /var/www/html/packages/php-oracledb-ext cargo build \
  && ddev exec -d /var/www/html/packages/php-oracledb-ext 'cp "$(php-config --extension-dir)/build/run-tests.php" /tmp/ \
    && php /tmp/run-tests.php -P -q --show-diff --set-timeout 120 tests'

# Core's suite, with the Extension built and loaded
ddev exec -d /var/www/html/packages/php-oracledb-ext cargo build \
  && ddev exec -d /var/www/html/packages/php-oracledb composer install --ignore-platform-req=ext-oracledb \
  && ddev exec -d /var/www/html/packages/php-oracledb vendor/bin/pest
```

Core's suite has two parts (`--testsuite <name>` runs one): `functional`
(Core's public API, `Oracle::connect()`) and `driver` (the Driver contract of
spec #32, `new ExtensionManager()->connect($config)`). Each file names its
TestCase with `uses()`; `tests/Functional/TestCase.php` and
`tests/Driver/TestCase.php` extend `tests/TestCase.php`.

What ends or hangs the PHP process, such as a PHP fatal error inside a native
call, is tested as PHPT in `packages/php-oracledb-ext/tests/`, never in Pest,
whose single process would die with it. Each test reaches Oracle through
`tests/connect.inc` (`ORACLE_CONNECT_STRING`, `ORACLE_USER` and
`ORACLE_PASSWORD`, the smoke test's names; by default `system` on the local
database below) and skips when no database answers.

The Extension's stub, `packages/php-oracledb-ext/oracledb.stub.php`, has a copy
in `packages/php-oracledb/stubs/` for PHPStan; change both together (CI fails
when they differ).

Core's suite fails on any PHP warning, notice or deprecation and runs with
`zend.exception_ignore_args=Off` (`phpunit.xml.dist`). Both suites reach Oracle
through `ORACLE_CONNECT_STRING`, `ORACLE_ADMIN_USER` and `ORACLE_ADMIN_PASSWORD`.
Their defaults (`phpunit.xml.dist`, and the Pool's tests in `pool.rs`) are a
local `gvenzl/oracle-free` on port 1521 started with `ORACLE_PASSWORD=oracle`;
ddev points them at its `oracle` service. The TLS tests run only when
`ORACLE_TLS_CONNECT_STRING` and `ORACLE_MTLS_CONNECT_STRING` are set, and the
DRCP tests need DRCP started; ddev's `oracle` container starts both
(`.ddev/oracle-startdb/`), and CI does the same. One Core test waits 61 s for
the Pool's idle ping; `--exclude-group slow` skips it. CI
(`.github/workflows/ci.yml`) runs both suites on PHP 8.4 NTS and ZTS.

The database image allows 200 processes, about 90 of them its own. CI raises
the limit to 400 first, because Core's suite holds about 60 Sessions by its
end (one for every Pool it created) and a burst of logons on top made the
listener refuse new ones with ORA-12516. If you hit ORA-12516 locally
(several suites at once), raise it while nothing else uses the database (it
restarts the instance) and it lasts until the next `ddev restart`:

```bash
ddev exec -s oracle bash -c "sqlplus -s -l / as sysdba <<'SQL'
alter system set processes = 400 scope = spfile;
shutdown immediate
startup
SQL"
```

Core `require`s `ext-oracledb`, but Composer runs without the Extension
loaded, hence `--ignore-platform-req=ext-oracledb`. The constraint
(`^0.1`) declares the oldest Extension Core works with;
`ExtensionManager` (`src/Driver/ExtensionManager.php`) refuses anything
outside `>= MINIMUM, < BREAKING` on the first `connect()`. Raise its
constants and the constraint together, and only after
releasing that Extension: its release is tagged `php-oracledb-ext-v<version>`,
and CI then runs Core's suite against the Extension built from that tag too
(`.github/scripts/extension-matrix.sh`). Until the minimum has a tag, it is the
checkout's own Extension and the regular legs cover it; running the workflow by
hand with `minimum-ref` builds that leg from any ref.

### The `oracledb` fork

The Rust thin Backend builds on [openrajska/rust-oracledb](https://github.com/openrajska/rust-oracledb),
our fork of Oracle's `oracledb` crate, pinned to the 26.0.0-beta.6 release
([ADR 0002](docs/adr/0002-rust-thin-backend-is-the-primary-backend.md),
condition C17). Its [RAJSKA.md](https://github.com/openrajska/rust-oracledb/blob/rajska/integration/RAJSKA.md)
is the workflow every fork patch follows and the procedure for upgrading the
pin.

The Extension depends on an exact commit of the fork's `rajska/integration`
branch, never on a branch name. Moving `rev` is a commit of its own:

```toml
oracledb = { git = "https://github.com/openrajska/rust-oracledb", rev = "<full sha>", version = "=26.0.0-beta.6" }
```

To work on a patch, clone the fork next to this repository. ddev mounts it,
and `ddev fork` runs `cargo` in it against the Oracle service:

```bash
git clone git@github.com:openrajska/rust-oracledb.git ../rust-oracledb
ddev restart
ddev fork run --locked --bin create_test_schema   # recreates the rsotest user
ddev fork test --locked --all-features            # the crate's own suite
```

## Releasing

Each package is published from a read-only split repository, which
Packagist and PIE read:

| Package | Split repository | Monorepo tag | Workflow |
|---|---|---|---|
| Extension | `openrajska/php-oracledb-ext` | `php-oracledb-ext-v<version>` | Release Extension (`release-extension.yml`) |
| Core | `openrajska/php-oracledb` | `php-oracledb-v<version>` | Release Core (`release-core.yml`) |

`split.yml` cuts each package folder with `git subtree split` and pushes it
to the split repository's `main` on every push to `main`. It can also be run
by hand (`gh workflow run split.yml`), and each release calls it to get the
split commit of its tag. Splits never cancel one another: they queue. The
split repositories' history starts at the move to the `oracledb` names; the
monorepo keeps the rest. Their issues and pull requests are turned off, and
nothing in them is edited by hand: the split never forces a push, so a
commit made there by hand stops it. The split and the releases run only in
`openrajska/php-oracle`, not in forks.

### Order

The Extension is released before the Core release that needs it. For 0.1.0:
the Extension first, then Core. A Core release that raises its minimum
Extension waits for that Extension's release (see
[Running the suites](#running-the-suites)).

### Releasing a package

1. For the Extension, set the crate's `version` in
   `packages/php-oracledb-ext/Cargo.toml` (and `Cargo.lock`). Its release
   fails when the tag's version differs from the crate's. Core declares no
   version: its tag gives it.
2. In the package's `CHANGELOG.md`, give the version's section its date
   (`## [0.1.0] - 2026-12-01`). The release notes are that section; the
   release fails without it.
3. Commit and push to `main`.
4. Tag that commit and push the tag:

   ```bash
   git tag php-oracledb-ext-v0.1.0
   git push origin php-oracledb-ext-v0.1.0
   ```

A release first checks that its tag is on `main`, that the changelog has
the version's section and, for the Extension, that the crate has that
version. The Extension's release then builds every binary, so a failed
build publishes nothing. Then it creates a draft release `v<version>` in
the split repository, targeting the split commit, with the changelog section
as its notes, uploads the binaries and publishes it. The `v<version>` tag is
created only at that moment, so a failure before it leaves at most a draft.
The musl arm64 build may fail without blocking the release; its binary is
then left out. Core's release does the same, with no binaries, on its split
repository. Each release ends with [the smoke test](#the-smoke-test).

Extension releases are immutable: once published, a binary can never be
replaced, and the fix for a wrong one is a new patch version.

### Re-running a failed release

If a release fails before it publishes, run its workflow by hand with the
same version:

```bash
gh workflow run release-extension.yml -f version=0.1.0
gh workflow run release-core.yml -f version=0.1.0
```

The run takes the workflows from `main`, and with them `release-check.sh`,
`release-published.sh`, `release.sh` and `split.sh`, so a fix to those is
picked up. It still
releases the tag: it checks the tag again, builds the binaries from the
tag's checkout (with that checkout's `build-extension.sh` and
`install-extension-build-tools.sh`), reuses the draft and replaces the
binaries it uploads again. The changelog section, the crate's version and
those two build scripts are read at the tag; to fix them, fix `main`, move
the tag to that commit and push it again (`git push -f origin <tag>`), which
starts the release again.

A published release is never changed. A run for a version the split
repository has already published says so after the check, skips everything
else, the smoke test included, and succeeds. To test a published release
again, run the smoke test by hand.

### The smoke test

Each release workflow ends by calling `smoke.yml` with the version it
published. In clean containers it installs the Extension with PIE and Core
with Composer, both from Packagist, and runs a query (on macOS it only
installs and loads the Extension). It first waits for the new version to
reach Packagist, then tests it against the latest published version of the
other package; while the other package has none, it skips. A target whose
binary the release left out (musl arm64, see above) is skipped with a
warning. Announce a release only after it passes. A failure after
publication is fixed by a new patch release.

To run it by hand, give the versions to test as `extension-version` and
`core-version`; each defaults to the latest version on Packagist:

```bash
gh workflow run smoke.yml -f extension-version=0.1.0 -f core-version=0.1.0
```

Before the first smoke test of a package, the maintainer registers its split
repository on Packagist.

### Renewing `SPLIT_TOKEN`

The split and the releases write to the split repositories with
`SPLIT_TOKEN`, a fine-grained personal access token. When it expires, both
stop until it is renewed.

> [!IMPORTANT]
> `SPLIT_TOKEN` expires on **2027-12-01**.

To renew it, before it expires:

1. Create a fine-grained token (GitHub → Settings → Developer settings →
   Fine-grained tokens) with resource owner `openrajska`, **Only select
   repositories**: `openrajska/php-oracledb` and `openrajska/php-oracledb-ext`,
   and one repository permission, **Contents: Read and write** (GitHub adds
   Metadata: Read-only). Nothing else.
2. Store it as the Actions secret `SPLIT_TOKEN` of `openrajska/php-oracle`:

   ```bash
   gh secret set SPLIT_TOKEN -R openrajska/php-oracle
   ```

3. Update the expiry date above, and revoke the old token.

## License

The whole repository is dual-licensed under either of

- the MIT license ([LICENSE-MIT](LICENSE-MIT)), or
- the Apache License, Version 2.0 ([LICENSE-APACHE](LICENSE-APACHE)),

at your option.

Unless you explicitly state otherwise, any contribution intentionally submitted
for inclusion in the work by you, as defined in the Apache-2.0 license, shall be
dual licensed as above, without any additional terms or conditions.

Every package manifest declares both licenses:

- `composer.json`: `"license": ["MIT", "Apache-2.0"]` (a list means "or")
- `Cargo.toml`: `license = "MIT OR Apache-2.0"`
