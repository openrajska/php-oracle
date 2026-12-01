<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Tests\Driver\Connection\TransactionTest;

use Closure;
use Rajska\Oracle\Database\Binds\Out;
use Rajska\Oracle\Database\Connection;
use Rajska\Oracle\Database\Exceptions\QueryException;
use Rajska\Oracle\Database\Exceptions\UnsupportedException;
use Rajska\Oracle\Database\Exceptions\UsageException;
use Rajska\Oracle\Database\Tests\Driver\TestCase;

uses(TestCase::class);

beforeEach(function (): void {
    schema()->run('create table tx_rows (id number(10) primary key, note varchar2(100))');
    schema()->run('create json collection table tx_docs');
    schema()->run(<<<'SQL'
        create procedure add_tx_row(p_id number) is
        begin
            insert into tx_rows (id) values (p_id);
        end;
        SQL);
    schema()->run(<<<'SQL'
        create function add_tx_row_count(p_id number) return number is
            l_count number;
        begin
            insert into tx_rows (id) values (p_id);
            select count(*) into l_count from tx_rows;
            return l_count;
        end;
        SQL);
});

/**
 * Statements that write tx_rows row 1: a DML, the blocks Core generates for
 * procedure() and function(), and a hand-written block.
 *
 * @return iterable<string, array{string, array<string, mixed>}>
 */
dataset('writes', function () {
    yield 'DML' => ['insert into tx_rows (id) values (:id)', ['id' => 1]];
    yield 'procedure block' => ['BEGIN add_tx_row(p_id => :b1); END;', ['b1' => 1]];
    yield 'function block' => ['BEGIN :b0 := add_tx_row_count(p_id => :b1); END;', ['b0' => new Out\Number(), 'b1' => 1]];
    yield 'writing block' => ['begin insert into tx_rows (id) values (:id); end;', ['id' => 1]];
    yield 'DML returning' => ['insert into tx_rows (id) values (:id) returning id into :back', ['id' => 1, 'back' => new Out\Number()]];
});

/**
 * Blocks that write tx_rows row 1, then give back a cursor whose two columns
 * share a name, which an associative row cannot hold.
 *
 * @return iterable<string, array{string, Closure(): array<string, mixed>}>
 */
dataset('unreadable blocks', function () {
    yield 'out cursor' => ['begin insert into tx_rows (id) values (1); open :c for select 1 a, 1 a from dual; end;', fn (): array => ['c' => new Out\RefCursor()]];
    yield 'implicit result' => ['declare c sys_refcursor; begin insert into tx_rows (id) values (1); open c for select 1 a, 1 a from dual; dbms_sql.return_result(c); end;', fn (): array => []];
});

describe('autocommit', function (): void {
    it('shows a write to another session at once', function (string $sql, array $binds): void {
        $connection = $this->connect();

        /** @var array<string, mixed> $binds */
        $connection->execute($sql, $binds, $this->options());

        expect(committed(otherSession()))->toBe([1]);
    })->with('writes');

    it('leaves nothing applied or locked after a failed statement', function (): void {
        $connection = $this->connect();
        $connection->execute('insert into tx_rows (id) values (1)', [], $this->options());

        $failing = fn (): mixed => $connection->execute(
            "begin update tx_rows set note = 'failed' where id = 1; insert into tx_rows (id) values (2); raise_application_error(-20043, 'fail'); end;",
            [],
            $this->options(),
        );

        expect($failing)->toThrow(function (QueryException $exception): void {
            expect($exception->getCode())->toBe(20043);
        })
            ->and(otherSession()->select('select id, note from tx_rows')->all())->toBe([['ID' => 1, 'NOTE' => null]])
            ->and(locked('tx_rows', 1))->toBeFalse();
    });

    it('commits nothing when a block ran but its results cannot be read', function (string $sql, Closure $binds): void {
        /** @var Closure(): array<string, mixed> $binds */
        $connection = $this->connect();

        $failing = fn (): mixed => $connection->execute($sql, $binds(), $this->options());

        expect($failing)->toThrow(UsageException::class, 'Two columns are named')
            ->and(committed(otherSession()))->toBeEmpty()
            ->and(locked('tx_rows', 1))->toBeFalse();
    })->with('unreadable blocks');

    it('leaves nothing when a dml ran but its returned values cannot be read', function (): void {
        $connection = $this->connect();

        $failing = fn (): mixed => $connection->execute(
            'insert into tx_docs values (\'{"name": "first"}\') returning data into :doc',
            ['doc' => new Out\Json()],
            $this->options(),
        );

        expect($failing)->toThrow(UnsupportedException::class, 'OSON id')
            ->and($this->value($connection, 'select count(*) from tx_docs'))->toBe(0);
    });

    it('adds no round trip to dml', function (bool $autocommit): void {
        $insert = 'insert into tx_rows (id) values (:id)';
        $connection = $this->connect();
        $sid = $this->sid($connection);
        $connection->execute($insert, ['id' => 1], $this->options());

        $trips = roundTrips($sid, fn (): mixed => $connection->execute($insert, ['id' => 2], $this->options(autocommit: $autocommit)));

        expect($trips)->toBe(1);
    })->with(['with autocommit' => [true], 'without autocommit' => [false]]);
});

describe('without autocommit', function (): void {
    it('keeps a write invisible until commit', function (): void {
        $connection = $this->connect();
        $connection->execute('insert into tx_rows (id) values (1)', [], $this->options(autocommit: false));

        $beforeCommit = committed(otherSession());

        $connection->commit();

        expect($beforeCommit)->toBeEmpty()
            ->and(committed(otherSession()))->toBe([1]);
    });

    it('undoes the write on rollback', function (): void {
        $connection = $this->connect();
        $connection->execute('insert into tx_rows (id) values (1)', [], $this->options(autocommit: false));

        $connection->rollback();

        expect($this->value($connection, 'select count(*) from tx_rows'))->toBe(0);
    });

    it('takes one round trip to commit or roll back', function (string $end): void {
        $connection = $this->connect();
        $sid = $this->sid($connection);
        $connection->execute('insert into tx_rows (id) values (1)', [], $this->options(autocommit: false));

        $trips = roundTrips($sid, $connection->$end(...));

        expect($trips)->toBe(1);
    })->with(['commit', 'rollback']);
});

/**
 * The committed ids in tx_rows, as another Session sees them.
 *
 * @return list<mixed>
 */
function committed(Connection $otherSession): array
{
    return array_column($otherSession->select('select id from tx_rows order by id')->all(), 'ID');
}
