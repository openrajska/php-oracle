# Changelog

All notable changes to `openrajska/php-oracledb-ext` are documented here.
The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and the project follows [Semantic Versioning](https://semver.org/spec/v2.0.0.html).
It is 0.x: the API may break between minor versions.

## [0.1.0] - Unreleased

### Added

- The `oracledb` extension: a Rust thin Backend for Oracle Database, built on
  our fork of the [`oracledb`](https://github.com/oracle/rust-oracledb) crate
  (26.0.0-beta.6). No Oracle Instant Client.
- Pre-built binaries for PHP 8.4, NTS and ZTS, installed with
  `pie install openrajska/php-oracledb-ext`:
  - Linux glibc x86_64 and arm64 (glibc 2.36 or newer);
  - Linux musl x86_64 and arm64 (Alpine);
  - macOS arm64.
- A build provenance attestation for every binary.
- The `pingInterval` key of `Connection::connect()`'s `$pool`, in
  milliseconds: a pooled Session idle for that long or more is pinged on
  acquire and dropped if the ping fails.
- The `oracledb.pool_idle_timeout` INI setting (600 s by default, `0` turns
  it off): a Pool with no Session on loan, and no `connect()` or Release for that
  long, is closed by a later `connect()`, which does not wait for its
  Sessions to log off. A negative value raises a warning and keeps `600`; a
  value that is not a number raises a warning and counts as `0`.

### Known issues

- After an object type is recreated, Sessions that used it before get
  ORA-00902 or ORA-00932 from the crate's type cache. Not analysed yet.
  Workaround: use standalone connections (`standalone: true`) where types
  change.
- Re-running a cached query after another Session invalidated its cursor
  failed with ORA-01002 or returned too few rows. It is fixed in our fork
  ([openrajska/rust-oracledb#14](https://github.com/openrajska/rust-oracledb/pull/14))
  and still open upstream
  ([oracle/rust-oracledb#106](https://github.com/oracle/rust-oracledb/issues/106)).
- Out of scope: Windows, macOS Intel, glibc older than 2.36, Native Network
  Encryption (NNE), Kerberos, LDAP and external authentication.

[0.1.0]: https://github.com/openrajska/php-oracledb-ext/releases/tag/v0.1.0
