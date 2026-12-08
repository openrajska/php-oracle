# Testing standards

Before committing, check every test against these rules. They are not
suggestions: a test that breaks one is rewritten.

## What Core tests

Each layer tests what its own code decides.

- **Core** tests everything its PHP code decides: values and their types,
  exceptions and their messages, config validation, transactions, binds and
  what comes back in them, row shapes, cursors, LOBs, calls to procedures and
  functions, DBMS_OUTPUT, events, and the Driver contract (`tests/Driver/`).
  These tests run against a real database.
- **The Extension** tests what its Rust code decides and a user of Core does
  not see directly: the pool opening, reusing, pinging and dropping Sessions,
  round trips, chunks, memory, processes, forks and INI settings. Those tests
  are PHPT in the Extension, never Pest in Core.

Coverage settles the doubt. If a Core test covers no Core line that another
test does not, and it checks something the Rust decides, it belongs to the
Extension.

Never test the database server, a dependency, the test framework, a test
helper, the packaging, or how a class is declared (`final`, enum values, a
parent class). Never start a process (`proc_open`), read `/proc` or change an
INI setting in a Core test. Never generate tests: write each case.

## Shape of a test

```php
describe('out binds', function (): void {
    it('should be able to read a number from a block', function (): void {
        $total = Out\Number::of();

        connect()->execute('begin :total := 42; end;', ['total' => $total]);

        expect($total->value())->toBe(42);
    });

    it('should not be able to read a text into a number', function (): void {
        $total = Out\Number::of();

        expect(fn () => connect()->execute("begin :total := 'forty'; end;", ['total' => $total]))
            ->toThrow(QueryFailed::class);
    });
});
```

- Arrange, act and assert, separated by a blank line, with no comments naming
  them. One behavior per test: two acts are two tests.
- Two shapes are allowed besides it:
  - an error merges the act and the assert:
    `expect(fn () => connect()->execute('select'))->toThrow(QueryFailed::class);`
  - a test with no state to arrange has only the act and the assert.
- No file-level `const`. Each test writes its SQL and values inline, even
  when the next test repeats them:

  ```php
  $total = connect()->select('select sum(total) from orders')->value();
  ```

  never `connect()->select(ORDER_TOTAL)` with a `const ORDER_TOTAL` above.

## Names

- A file groups its tests in `describe()` blocks, one per subject. The subject
  is in sentence case, all lower case and without code: `out binds`,
  `closing the connection`, never `Connection::close()`.
- A `describe()` holds every test of its subject. Never one `describe()` per
  `it()`: a `describe()` with a single `it()` means the subject is too narrow,
  so it joins the subject it belongs to.
- A test is an `it()` whose name completes "it …". Prefer
  `should be able to …` and `should not be able to …`:
  `it('should not be able to bind a float beyond binary_float')`.
- When the behavior is not something the code is able to do, use the plain
  verb: `it('rolls back when the closure throws')`.
- Pest prints `out binds → it should be able to read a number from a block`.
  Read it aloud; if it is not a sentence, rename.
- A hook only one subject needs goes inside that subject's `describe()`.

## Datasets

Use a dataset only when the behavior is the same and only the input varies. If
one case accepts and another refuses, they are two tests.

- **Inline by default.** One test, its cases next to it:

  ```php
  it('should be able to bind a number', function (int|float $number): void { … })
      ->with([0, -1, 0.5]);
  ```

- **A plain list by default.** Add keys only when a value does not name
  itself: `->with(['Total', 'total', 'TOTAL'])`, but
  `->with(['a duplicate email' => ['ada@example.com', 1]])`.
- **At most three parameters per case.** A case that needs more is a test
  of its own.

- **A named `dataset()`** only when two or more tests in the same file share
  it. It lives in that file; never copy it.
- **A whole `describe()`** that runs on the same cases takes them once:
  `describe('number binds', function (): void { … })->with([...]);`
- **An array, not `yield`.** Reach for a generator only when an array cannot
  express the cases.
- **Keys and names in sentence case:** `'a negative amount'`,
  `dataset('versions below the range', …)`; never `'Negative'`, `'nVarchar'`
  or `versionsBelowTheRange`.
- **A closure only when the value needs the test.** Pest resolves it after
  `beforeEach()`, so it may use the connection. A scalar goes in as it is:

  ```php
  ->with(['an open cursor' => [fn () => connect()->cursor('select 1 from dual')], 'zero' => [0]])
  ```

## Expectations

- Assert with `expect()` and chain with `->and()`.
- An assertion repeated across files becomes a custom expectation in
  `tests/Pest.php`, named like Pest's: `toHaveOutValues()`, `toHaveRow()`,
  `toBeLocked()`.

  ```php
  expect('orders')->toHaveRow(['id' => 1, 'status' => 'paid']);
  ```

- `assert()` only tells PHPStan a type the next line needs. It is never what
  the test checks:

  ```php
  $cursor = $row->cursor('lines');
  assert($cursor !== null);
  ```

## Exceptions

- Never `try`/`catch` in a test. Use `toThrow()` with the class and the
  message:
  `expect(fn () => $config->validate())->toThrow(InvalidConfig::class, 'maxConnections must be at least 1, got 0.');`
- To check more than the class and the message, pass a typed closure:
  `->toThrow(function (QueryFailed $e): void { expect($e->code())->toBe(1); });`
- An error is tested with the behavior that raises it, never in a file of its
  own and never through the exception's getters alone.

## Time

Never wait a production duration. A timeout, an interval or a delay is a
setting: give it the smallest value that still proves the behavior and test
with that.

```php
$connection = connect(callTimeout: 0.5);
```

If the code does not let the test choose the value, make it a parameter or a
setting first (see Coverage).

## Data and connections

- A test file creates every table and object it reads, in `beforeEach`, through
  `schema()->run()`. There are no data fixtures and no shared state between
  files.
- The database is emptied before every test (`RefreshDatabase`).
- A test opens its connections with `connect()` and they close after it. Never
  keep one in a property (`$this->connection`).
- `otherSession()` is another user of the database, for what the test must see
  from outside its own transaction.
- Anything that outlives a test (a pool, a cache) is used only by the test of
  that thing, and asked for explicitly.

## Structure

- `tests/TestCase.php` is the root. Each module has `tests/<Module>/TestCase.php`
  extending it.
- Every file declares its TestCase with `uses(TestCase::class)`.
- Helpers are public methods of traits the TestCase uses. Their procedural
  shortcuts (`connect()`, `schema()`) live in `tests/Pest.php` and call
  `test()->method()`.
- No `Support/` folder and no helper classes. A value a test needs of its own
  type is an anonymous class in the test.
- The one exception: an enum the test passes to the library as a value, since
  PHP has no anonymous enum. It lives in `tests/Fixtures/Enums/`, one per
  file, with only the cases a test uses. Reuse one that is there; add one only
  for a kind not there yet (string-backed, int-backed, pure). Never an enum
  only to name test data.

## Coverage

- Coverage is 100%, reached only through behavior tests.
- An uncovered line is one of three things:
  1. a missing behavior test: write it;
  2. dead code: delete it;
  3. a dependency the test cannot control (a global function, a clock, a
     duration): pass it in, through the constructor or a parameter, and give
     the test its value.
- Replace only one of this package's contracts with a stub
  (`createStub(Contract::class)`), and only when the behavior is Core logic that
  needs no database. Never mock a global function or a static call, and never
  mark a line ignored.

## Checklist

- [ ] Every test is an `it()` inside a `describe()`, both in sentence case, and
      reads as a sentence.
- [ ] Every `describe()` groups the tests of one subject, never one per `it()`.
- [ ] Every test checks one behavior that Core's code decides.
- [ ] Arrange, act and assert are separated by blank lines.
- [ ] Datasets are inline unless shared, plain lists unless a value needs a
      key, arrays without `yield`, keys in sentence case, at most three
      parameters per case.
- [ ] No file-level `const`, no `try`/`catch`, no generated tests, no copied
      datasets, no processes.
- [ ] No test waits a production duration.
- [ ] Every object the file reads is created in the file.
- [ ] No connection or pool outlives its test.
- [ ] Coverage is 100% without ignored lines.
