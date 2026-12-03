# PHP Oracle Database Extension

`openrajska/php-oracledb-ext` is the `oracledb` PHP extension, written in Rust
on ext-php-rs and the `oracledb` crate. It is the Rust thin Backend of Core
(`packages/php-oracledb`), which reaches it through the Driver contract.

- `src/`: the Rust code, with its unit tests at the end of each file.
- `tests/`: the PHPT tests, with `connect.inc` and `skipif.inc`.
- `oracledb.stub.php`: the PHP signatures; Core keeps a copy in its `stubs/`,
  and both change together.

## Coding standards

Before writing or reviewing Rust in this package, read
[CODING_STANDARDS.md](CODING_STANDARDS.md). Before writing or reviewing a test,
read [TESTING_STANDARDS.md](TESTING_STANDARDS.md).
