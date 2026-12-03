<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Tests\Driver\Connection\TransactionTest;

use Rajska\Oracle\Database\Binds\Out;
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

describe('autocommit', function (): void {
    it('should be able to show a write to another session at once', function (string $sql, array $binds): void {
        $connection = session();

        /** @var array<string, mixed> $binds */
        $connection->execute($sql, $binds, $this->options());

        expect('tx_rows')->toHaveRowCount(1);
    })->with([
        'an insert' => ['insert into tx_rows (id) values (:id)', ['id' => 1]],
        'the block of a procedure call' => ['BEGIN add_tx_row(p_id => :b1); END;', ['b1' => 1]],
        'the block of a function call' => ['BEGIN :b0 := add_tx_row_count(p_id => :b1); END;', ['b0' => new Out\Number(), 'b1' => 1]],
        'a block that writes' => ['begin insert into tx_rows (id) values (:id); end;', ['id' => 1]],
        'an insert returning' => ['insert into tx_rows (id) values (:id) returning id into :back', ['id' => 1, 'back' => new Out\Number()]],
    ]);

    it('leaves nothing applied or locked after a failed block', function (): void {
        $connection = session();
        $connection->execute('insert into tx_rows (id) values (1)', [], $this->options());

        expect(fn (): mixed => $connection->execute(
            "begin update tx_rows set note = 'failed' where id = 1; insert into tx_rows (id) values (2); raise_application_error(-20043, 'fail'); end;",
            [],
            $this->options(),
        ))
            ->toThrow(function (QueryException $exception): void {
                expect($exception->getCode())->toBe(20043);
            })
            ->and(otherSession()->select('select id, note from tx_rows')->all())->toBe([['ID' => 1, 'NOTE' => null]])
            ->and(locked('tx_rows', 1))->toBeFalse();
    });

    it('commits nothing when a block ran but its results cannot be read', function (string $sql, array $binds): void {
        $connection = session();

        /** @var array<string, mixed> $binds */
        expect(fn (): mixed => $connection->execute($sql, $binds, $this->options()))
            ->toThrow(UsageException::class, 'Two columns are named')
            ->and('tx_rows')->toHaveRowCount(0)
            ->and(locked('tx_rows', 1))->toBeFalse();
    })->with([
        'an out cursor' => ['begin insert into tx_rows (id) values (1); open :c for select 1 a, 1 a from dual; end;', ['c' => new Out\RefCursor()]],
        'an implicit result' => ['declare c sys_refcursor; begin insert into tx_rows (id) values (1); open c for select 1 a, 1 a from dual; dbms_sql.return_result(c); end;', []],
    ]);

    it('leaves nothing when a dml ran but its returned values cannot be read', function (): void {
        $connection = session();

        expect(fn (): mixed => $connection->execute('insert into tx_docs values (\'{"name": "first"}\') returning data into :doc', ['doc' => new Out\Json()], $this->options()))
            ->toThrow(UnsupportedException::class, 'OSON id')
            ->and($this->value($connection, 'select count(*) from tx_docs'))->toBe(0);
    });
});

describe('without autocommit', function (): void {
    it('keeps a write invisible to another session until commit', function (): void {
        $connection = session();

        $connection->execute('insert into tx_rows (id) values (1)', [], $this->options(autocommit: false));

        expect('tx_rows')->toHaveRowCount(0);
    });

    it('should be able to commit a write', function (): void {
        $connection = session();
        $connection->execute('insert into tx_rows (id) values (1)', [], $this->options(autocommit: false));

        $connection->commit();

        expect('tx_rows')->toHaveRowCount(1);
    });

    it('should be able to roll back a write', function (): void {
        $connection = session();
        $connection->execute('insert into tx_rows (id) values (1)', [], $this->options(autocommit: false));

        $connection->rollback();

        expect($this->value($connection, 'select count(*) from tx_rows'))->toBe(0);
    });
});
