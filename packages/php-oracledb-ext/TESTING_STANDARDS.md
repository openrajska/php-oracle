# Testing standards

Before committing, check every test against these rules. They are not
suggestions: a test that breaks one is rewritten.

## What the Extension tests

Each layer tests what its own code decides. Core tests what its PHP decides:
values, types, exceptions, the Driver contract. The Extension tests what its
Rust decides and a user of Core does not see directly:

- the pool opening, reusing, pinging and dropping Sessions;
- round trips, chunks and memory;
- processes and forks, PHP fatal errors, INI settings.

Never test the database server, the `oracledb` crate, ext-php-rs or PHP
itself.

There are two kinds of test, and each behavior lives in exactly one:

| What | Where | Run by |
|---|---|---|
| Behavior PHP can provoke | `tests/*.phpt` | php-src's `run-tests.php` |
| A pure Rust function, or what PHP cannot provoke (threads, a fork at a chosen point, MSHUTDOWN) | `#[cfg(test)] mod tests` at the end of the file | `cargo nextest run` |

There are no Rust integration tests in `tests/`: the crate is a `cdylib`, and
behavior seen from PHP is PHPT.

## PHPT

```
--TEST--
should be able to ping a session idle for longer than the ping interval
--SKIPIF--
<?php require __DIR__ . '/skipif.inc'; ?>
--FILE--
<?php
require __DIR__ . '/connect.inc';
…
?>
--EXPECT--
pinged
```

- One behavior per file. The `--TEST--` line completes "it …", in sentence
  case: `should be able to …`, `should not be able to …`, or the plain verb
  when it is not a capability.
- The file is `<area>_<behavior>.phpt` in snake case:
  `pool_ping_idle_session.phpt`. A regression of a GitHub issue starts with
  its number: `gh102_out_bind.phpt`.
- `tests/` stays flat.
- Every file skips without a database (`--SKIPIF--` with `skipif.inc`) and
  connects through `connect.inc`.
- An INI setting goes in `--INI--`, an environment variable in `--ENV--`;
  never `ini_set()` or `putenv()` in `--FILE--`.
- The `--FILE--` arranges, acts, and prints only what the test checks. Use
  `--EXPECT--`; use `--EXPECTF--` only for the parts that change between runs
  (`%s`, `%d`).

## Rust tests

```rust
#[test]
fn classifies_ora_12170_as_a_connection_error() {
    let code = 12170;

    let kind = kind_of(code);

    assert_eq!(kind, Kind::Connection);
}
```

- A test is named after its behavior in snake case, without a `test_` prefix.
- Set up, run, assert, separated by a blank line. One behavior per test.
- Assert with `assert_eq!`, `assert_ne!` and `assert!`.
- When only the input varies, one `rstest` test with a `#[case]` per input,
  not copies of the test and not a `for` loop inside one:

  ```rust
  #[rstest]
  #[case::a_quoted_name("\"Lines\"", "Lines")]
  #[case::an_unquoted_name("lines", "LINES")]
  fn resolves_a_type_name(#[case] name: &str, #[case] resolved: &str) { … }
  ```

- A shared value several tests build the same way is an `rstest` fixture.
- `cargo nextest run` gives every test its own process, so a test that forks
  or touches global state needs no lock to run alone.

## Time

Never wait a production duration. A timeout, an interval or a delay is a
setting: give it the smallest value that still proves the behavior. If the
code does not let the test choose it, make it a setting first.

## Checklist

- [ ] Every test checks one behavior the Extension's Rust decides.
- [ ] Behavior PHP can provoke is a PHPT; the rest is a Rust unit test.
- [ ] Every PHPT is `<area>_<behavior>.phpt`, skips without a database and
      reads as a sentence in `--TEST--`.
- [ ] Every Rust test is a snake case behavior, with cases in `#[case]`.
- [ ] No test waits a production duration.
