<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Tests\Driver\Connection\PoolTest;

use Closure;
use Rajska\Oracle\Database\Contracts\Driver\Session;
use Rajska\Oracle\Database\Exceptions\ConnectionException;
use Rajska\Oracle\Database\Exceptions\PoolExhaustedException;
use Rajska\Oracle\Database\Statement\KeyCase;
use Rajska\Oracle\Database\Statement\NumberMode;
use Rajska\Oracle\Database\Statement\RowShape;
use Rajska\Oracle\Database\Statement\ValueMapping;
use Rajska\Oracle\Database\Tests\Driver\TestCase;
use Rajska\Oracle\Database\Tracing;

uses(TestCase::class);

beforeEach(function (): void {
    schema()->run('create table pool_rows (id number(10) primary key, note varchar2(100))');

    schema()->run('insert into pool_rows (id) values (1)');
});

/**
 * @return iterable<string, array{array<string, mixed>}>
 */
dataset('fieldsOutsideThePoolKey', function () {
    yield 'values' => [['values' => new ValueMapping(numbers: NumberMode::Float)]];
    yield 'rowShape' => [['rowShape' => RowShape::List]];
    yield 'keyCase' => [['keyCase' => KeyCase::Lower]];
    yield 'tracing' => [['tracing' => new Tracing(module: 'another module')]];
    yield 'callTimeout' => [['callTimeout' => 30]];
    yield 'fetchSize' => [['fetchSize' => 7]];
});

/**
 * What the last calls before a Release left: never a transaction.
 *
 * @return iterable<string, array{Closure(Session): mixed}>
 */
dataset('nothingOpen', function () {
    $autocommit = TestCase::options();
    yield 'no call' => [static fn (Session $c): null => null];
    yield 'a query' => [static fn (Session $c): array => TestCase::rows($c, 'select id from pool_rows')];
    yield 'a DML under Autocommit' => [static fn (Session $c): mixed => $c->execute('insert into pool_rows (id) values (2)', [], $autocommit)];
    yield 'a block under Autocommit' => [static fn (Session $c): mixed => $c->execute("begin update pool_rows set note = 'block' where id = 1; end;", [], $autocommit)];
    yield 'SELECT … FOR UPDATE under Autocommit' => [static fn (Session $c): array => TestCase::rows($c, 'select id from pool_rows for update')];
    yield 'commit()' => [static function (Session $c): void {
        $c->execute('insert into pool_rows (id) values (2)', [], TestCase::options(autocommit: false));
        $c->commit();
    }];
    yield 'rollback()' => [static function (Session $c): void {
        $c->execute('insert into pool_rows (id) values (2)', [], TestCase::options(autocommit: false));
        $c->rollback();
    }];
});

describe('pool size', function (): void {
    it('throws pool exhausted exception naming the acquire timeout when every session is held', function (): void {
        $fields = $this->ownPool() + ['maxConnections' => 1, 'acquireTimeout' => 0.25];
        $this->connect(...$fields);

        $connect = fn (): Session => $this->connect(...$fields);

        expect($connect)->toThrow(function (PoolExhaustedException $exception): void {
            expect($exception->getCode())->toBe(0)
                ->and($exception->getMessage())->toContain('acquireTimeout')
                ->and($exception->sql())->toBeNull();
        });
    });
});

describe('pool keys', function (): void {
    it('shares one pool between configs that differ only outside the pool key', function (array $difference): void {
        $fields = $this->ownPool() + ['maxConnections' => 1, 'acquireTimeout' => 0.25];
        $held = $this->connect(...$fields);
        $sid = $this->sid($held);
        expect(fn (): Session => $this->connect(...$difference, ...$fields))->toThrow(PoolExhaustedException::class);
        $held->close();

        $next = $this->connect(...$difference, ...$fields);

        expect($this->sid($next))->toBe($sid);
    })->with('fieldsOutsideThePoolKey');

    it('gives another pool for a different statement cache size', function (): void {
        $fields = $this->ownPool() + ['maxConnections' => 1, 'acquireTimeout' => 0.25];
        $held = $this->connect(...$fields);

        $other = $this->connect(...['statementCacheSize' => 7] + $fields);

        expect($this->sid($other))->not->toBe($this->sid($held));
    });

    it('gives another pool for a different ping interval', function (): void {
        $fields = $this->ownPool() + ['maxConnections' => 1, 'acquireTimeout' => 0.25];
        $held = $this->connect(...$fields);

        $other = $this->connect(...['pingInterval' => 30] + $fields);

        expect($this->sid($other))->not->toBe($this->sid($held));
    });

    it('gives another pool for a different password', function (): void {
        $fields = $this->ownPool() + ['maxConnections' => 1, 'acquireTimeout' => 0.25];
        $this->connect(...$fields)->close();

        // The first Pool's Session is free: a shared Pool would hand it over,
        // while a Pool of its own logs on and fails.
        $connect = fn (): Session => $this->connect(...['password' => 'not-the-password'] + $fields);

        expect($connect)->toThrow(function (ConnectionException $exception): void {
            expect($exception->getCode())->toBe(1017);
        });
    });
});

describe('release', function (): void {
    it('makes no round trip when no transaction is open', function (Closure $work): void {
        $fields = $this->ownPool() + ['maxConnections' => 1];
        $this->connect(...$fields)->close();
        $connection = $this->connect(...$fields);
        $sid = $this->sid($connection);
        $work($connection);

        $trips = roundTrips($sid, $connection->close(...));

        expect($trips)->toBe(0);
    })->with('nothingOpen');
});
