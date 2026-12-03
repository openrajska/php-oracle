<?php

declare(strict_types = 1);

use Pest\Expectation;
use Rajska\Oracle\Database\Connection;
use Rajska\Oracle\Database\Contracts\Driver\Session;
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
 * Whether another transaction holds the row.
 */
function locked(string $table, int $id): bool
{
    return test()->locked($table, $id);
}

/**
 * Kills a Session as a DBA would.
 */
function kill(int $sid, bool $immediate = true): void
{
    test()->kill($sid, $immediate);
}

/**
 * A temporal value as the tests compare it: a date's fields with its signed
 * year, µs and zone (`+2026-03-01 10:00:00.000000 UTC`); an interval's fields
 * with its sign (`-0Y0M3DT4H5M6S.789000`); anything else as it is.
 */
function temporalText(mixed $value): mixed
{
    return match (true) {
        $value instanceof DateTimeImmutable => $value->format('X-m-d H:i:s.u e'),
        $value instanceof DateInterval => sprintf(
            '%s%dY%dM%dDT%dH%dM%dS.%06d',
            $value->invert === 1 ? '-' : '+',
            $value->y,
            $value->m,
            $value->d,
            $value->h,
            $value->i,
            $value->s,
            (int) round($value->f * 1e6),
        ),
        default => $value,
    };
}

/**
 * Runs $test with PHP's default zone set to $zone. Sessions take the zone
 * when they are created, so each zone needs Pools of its own.
 *
 * @template T
 *
 * @param Closure(): T $test
 *
 * @return T
 */
function inTimeZone(string $zone, Closure $test): mixed
{
    $previous = date_default_timezone_get();
    date_default_timezone_set($zone);

    try {
        return $test();
    } finally {
        date_default_timezone_set($previous);
    }
}
