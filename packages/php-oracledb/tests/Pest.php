<?php

declare(strict_types = 1);

use Pest\Expectation;
use Rajska\Oracle\Database\Connection;
use Rajska\Oracle\Database\Contracts\Driver\Cursor;
use Rajska\Oracle\Database\Contracts\Driver\Session;
use Rajska\Oracle\Database\Driver\Options;
use Rajska\Oracle\Database\Statement\Execution;

/**
 * A standalone Connection to the test's schema, closed after the test.
 * Named arguments override config fields: `connect(callTimeout: 0.5)`.
 */
function connect(mixed ...$fields): Connection
{
    return test()->connect(...$fields);
}

/**
 * A standalone Driver Session to the test's schema, closed after the test,
 * for the Driver contract's tests. Named arguments override config fields:
 * `session(statementCacheSize: 0)`.
 */
function session(mixed ...$fields): Session
{
    return test()->session(...$fields);
}

/**
 * The value of each named OUT bind of an Execution:
 * `expect($execution)->toHaveOutValues(['total' => 42])`.
 */
expect()->extend('toHaveOutValues', function (array $values): Expectation {
    /** @var Expectation<mixed> $this */
    $execution = $this->value;
    assert($execution instanceof Execution);
    foreach ($values as $name => $value) {
        expect($execution->out((string) $name)->value())->toBe($value, "OUT bind '$name'");
    }

    return $this;
});

/**
 * How many rows a table holds as another Session sees it, committed rows
 * only: `expect('orders')->toHaveRowCount(3)`.
 */
expect()->extend('toHaveRowCount', function (int $count): Expectation {
    /** @var Expectation<mixed> $this */
    $table = $this->value;
    assert(is_string($table));
    expect(otherSession()->select("select count(*) from $table")->value())->toBe($count, "Rows committed in $table");

    return $this;
});

/**
 * A temporal value, or each value of a row, as the tests compare it: a
 * date's fields with its signed year, µs and zone, an interval's fields with
 * its sign, anything else as it is. The expected side may hold that text or
 * the values themselves:
 * `expect($row)->toMatchTemporal(['CREATED' => '+2026-03-01 10:00:00.000000 UTC'])`.
 */
expect()->extend('toMatchTemporal', function (mixed $expected): Expectation {
    /** @var Expectation<mixed> $this */
    $text = static fn (mixed $value): mixed => \is_array($value)
        ? array_map(test()->temporalText(...), $value)
        : test()->temporalText($value);
    expect($text($this->value))->toBe($text($expected));

    return $this;
});

/**
 * Whether another transaction holds a row, given as its table and id:
 * `expect(['orders' => 1])->toBeLocked()`.
 */
expect()->extend('toBeLocked', function (): Expectation {
    /** @var Expectation<mixed> $this */
    $row = $this->value;
    assert(\is_array($row) && \count($row) === 1);
    $table = (string) array_key_first($row);
    $id = $row[$table];
    assert(\is_int($id));
    $locked = test()->locked($table, $id);
    assert(\is_bool($locked));
    expect($locked)->toBeTrue("Row $id of $table is locked");

    return $this;
});

/**
 * The Connection the running test creates and seeds its objects through.
 */
function schema(): Connection
{
    return test()->schema();
}

/**
 * Another Session, as a second user sees the database: committed rows only.
 */
function otherSession(): Connection
{
    return test()->otherSession();
}

/**
 * Kills a Session as a DBA would.
 */
function kill(int $sid, bool $immediate = true): void
{
    test()->kill($sid, $immediate);
}

/**
 * Runs $test with PHP's default zone set to $zone.
 *
 * @template T
 *
 * @param Closure(): T $test
 *
 * @return T
 */
function inTimeZone(string $zone, Closure $test): mixed
{
    return test()->inTimeZone($zone, $test);
}

/**
 * Driver Options, with named arguments for the fields that differ from the
 * defaults: `options(autocommit: false)`.
 */
function options(mixed ...$fields): Options
{
    return test()->options(...$fields);
}

/**
 * The Cursor of a query run through a Driver Session.
 *
 * @param array<string, mixed> $binds
 */
function cursor(Session $connection, string $sql, array $binds = [], Options | null $options = null): Cursor
{
    return test()->cursor($connection, $sql, $binds, $options);
}

/**
 * Every row of a query run through a Driver Session.
 *
 * @param array<string, mixed> $binds
 *
 * @return list<array<int|string, mixed>>
 *
 * @phpstan-impure
 */
function rows(Session $connection, string $sql, array $binds = [], Options | null $options = null): array
{
    return test()->rows($connection, $sql, $binds, $options);
}

/**
 * The first column of the first row of a query run through a Driver
 * Session, without Autocommit.
 *
 * @param array<string, mixed> $binds
 */
function value(Session $connection, string $sql, array $binds = []): mixed
{
    return test()->value($connection, $sql, $binds);
}

/**
 * The SID of a Connection's or a Driver Session's database session.
 */
function sid(Connection | Session $connection): int
{
    return test()->sid($connection);
}

/**
 * A decoded JSON value with its object keys sorted at every level.
 */
function sortedKeys(mixed $value): mixed
{
    return test()->sortedKeys($value);
}

/**
 * Every chunk of a Driver LOB Locator, from where its reads stand.
 */
function read(mixed $lob): string
{
    return test()->read($lob);
}

/**
 * Driver rows with each LOB read to its contents, and contents longer than
 * 1 KiB replaced by their MD5.
 *
 * @param list<array<int|string, mixed>> $rows
 *
 * @return list<array<int|string, mixed>>
 */
function comparable(array $rows): array
{
    return test()->comparable($rows);
}

/**
 * The large CLOB the LOB tests seed as row 4.
 */
function largeText(): string
{
    return test()->largeText();
}

/**
 * The large BLOB the LOB tests seed as row 4.
 */
function largeBinary(): string
{
    return test()->largeBinary();
}

/**
 * An open stream at the start of $contents.
 *
 * @return resource
 */
function stream(string $contents)
{
    return test()->stream($contents);
}

/**
 * The same target as an Easy Connect string, as a full descriptor.
 */
function descriptor(string $easyConnect): string
{
    return test()->descriptor($easyConnect);
}

/**
 * A new directory holding a tnsnames.ora with these entries, removed after
 * the test.
 *
 * @param array<string, string> $entries
 */
function tnsnames(array $entries): string
{
    return test()->tnsnames($entries);
}

/**
 * Points TNS_ADMIN at a new tnsnames.ora with these entries until the test
 * ends.
 *
 * @param array<string, string> $entries
 */
function tnsAdmin(array $entries): void
{
    test()->tnsAdmin($entries);
}

/**
 * A connect string from the environment; the test is skipped without it.
 */
function connectString(string $variable): string
{
    return test()->connectString($variable);
}

/**
 * A client wallet directory of fixtures/tls/client.
 */
function wallet(string $name): string
{
    return test()->wallet($name);
}

/**
 * Whether the ExtensionManager still holds $secret.
 */
function adapterHolds(string $secret): bool
{
    return test()->adapterHolds($secret);
}
