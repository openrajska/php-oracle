# Changelog

All notable changes to `openrajska/php-oracledb` are documented here.
The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and the project follows [Semantic Versioning](https://semver.org/spec/v2.0.0.html).
It is 0.x: the API may break between minor versions.

## [0.1.0] - Unreleased

### Added

- A typed API for Oracle Database under `Rajska\Oracle\Database\`:
  `Oracle::connect()`, `select()`, `run()`, `procedure()`, `function()` and
  `transaction()`.
- REF CURSORs, typed OUT and IN OUT binds, Implicit results, Objects and
  Collections, LOBs, JSON and VECTOR.
- Array DML with per-row errors.
- A Pool per config kept by the process, Standalone Connections, TLS, DRCP,
  proxy users, timeouts and Tracing.
- `ConnectionConfig`'s `pingInterval` (60 s by default): how long a pooled
  Session may sit idle before `connect()` pings it. It is part of the Pool
  key.
- Runs on the `oracledb` extension (`ext-oracledb ^0.1`), from
  `openrajska/php-oracledb-ext`, on PHP 8.4 NTS and ZTS.

### Known issues

- After an object type is recreated, Sessions that used it before get
  ORA-00902 or ORA-00932 from the crate's type cache. Not analysed yet.
  Workaround: use standalone connections (`standalone: true`) where types
  change.
- Re-running a cached query after another Session invalidated its cursor
  failed with ORA-01002 or returned too few rows. It is fixed in our fork of
  the `oracledb` crate
  ([openrajska/rust-oracledb#14](https://github.com/openrajska/rust-oracledb/pull/14)),
  which the Extension uses, and still open upstream
  ([oracle/rust-oracledb#106](https://github.com/oracle/rust-oracledb/issues/106)).
- Out of scope: Windows, macOS Intel, glibc older than 2.36, Native Network
  Encryption (NNE), Kerberos, LDAP and external authentication.
- The rest is in [Known limitations](docs/known-limitations.md).

[0.1.0]: https://github.com/openrajska/php-oracledb/releases/tag/v0.1.0
