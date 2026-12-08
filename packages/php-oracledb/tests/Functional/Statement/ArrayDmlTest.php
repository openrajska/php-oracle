<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Tests\Functional\Statement\ArrayDmlTest;

use Rajska\Oracle\Database\Binds\Out;
use Rajska\Oracle\Database\Exceptions\ArrayDmlFailedException;
use Rajska\Oracle\Database\Exceptions\UsageException;
use Rajska\Oracle\Database\Statement\ArrayDml;
use Rajska\Oracle\Database\Tests\Functional\TestCase;

uses(TestCase::class);

beforeEach(function (): void {
    schema()->run(<<<'SQL'
        create table batch_rows (
            id number(10) primary key,
            code varchar2(10) not null unique,
            qty number(10) not null check (qty >= 0)
        )
        SQL);
    schema()->run('create table array_dml_marks (id number(10) primary key)');
});

describe('running many rows', function (): void {
    it('should be able to run a statement once per row', function (): void {
        $arrayDml = connect()->runMany('insert into batch_rows (id, code, qty) values (:id, :code, :qty)', [['id' => 1, 'code' => 'c1', 'qty' => 1], ['id' => 2, 'code' => 'c2', 'qty' => 2], ['id' => 3, 'code' => 'c3', 'qty' => 3]]);

        expect($arrayDml->affected())->toBe(3)
            ->and($arrayDml)->toHaveCount(3);
    });

    it('should be able to commit the rows under autocommit', function (): void {
        connect()->runMany('insert into batch_rows (id, code, qty) values (:id, :code, :qty)', [['id' => 1, 'code' => 'c1', 'qty' => 1], ['id' => 2, 'code' => 'c2', 'qty' => 2], ['id' => 3, 'code' => 'c3', 'qty' => 3]]);

        expect('batch_rows')->toHaveRowCount(3);
    });

    it('should be able to sum the rows every bind row touched', function (): void {
        $connection = connect();
        $connection->runMany('insert into batch_rows (id, code, qty) values (:id, :code, :qty)', [['id' => 1, 'code' => 'c1', 'qty' => 1], ['id' => 2, 'code' => 'c2', 'qty' => 2], ['id' => 3, 'code' => 'c3', 'qty' => 3]]);

        $arrayDml = $connection->runMany('update batch_rows set qty = 0 where id >= :low', [['low' => 2], ['low' => 1]]);

        expect($arrayDml)->toHaveCount(2)
            ->and($arrayDml->affected())->toBe(5);
    });

    it('should be able to run no rows', function (): void {
        $arrayDml = connect()->runMany('insert into batch_rows (id, code, qty) values (:id, :code, :qty)', []);

        expect($arrayDml)->toBeEmpty()
            ->and($arrayDml->affected())->toBe(0);
    });
});

describe('out values', function (): void {
    it('should be able to read one value per row in order from returning into', function (): void {
        $connection = connect();
        $connection->runMany('insert into batch_rows (id, code, qty) values (:id, :code, :qty)', [['id' => 1, 'code' => 'c1', 'qty' => 1], ['id' => 2, 'code' => 'c2', 'qty' => 2], ['id' => 3, 'code' => 'c3', 'qty' => 3]]);

        $arrayDml = $connection->runMany('update batch_rows set qty = qty + 1 where id >= :low returning id into :ids', [
            ['low' => 3, 'ids' => new Out\Number()],
            ['low' => 9, 'ids' => new Out\Number()],
        ]);

        [$first, $second] = $arrayDml->out('ids');
        expect($first->list())->toBe([3])
            ->and($second->list())->toBeEmpty();
    });

    it('should be able to read one value per row in order from a block', function (): void {
        $arrayDml = connect()->runMany('begin :label := :prefix || :n; end;', [
            ['n' => 1, 'prefix' => 'a', 'label' => new Out\Varchar()],
            ['n' => 2, 'prefix' => 'b', 'label' => new Out\Varchar()],
        ]);

        [$first, $second] = $arrayDml->out('label');
        expect($first->string())->toBe('a1')
            ->and($second->string())->toBe('b2');
    });

    it('should not be able to read a name that has no out value', function (string $name, string $message): void {
        $arrayDml = connect()->runMany('begin :label := :prefix; end;', [['prefix' => 'a', 'label' => new Out\Varchar()]]);

        expect(fn (): array => $arrayDml->out($name))->toThrow(UsageException::class, $message);
    })->with([
        'an unknown name' => ['missing', "No OUT bind is named 'missing'; they are 'label'."],
        'an in only name' => ['PREFIX', "Bind 'prefix' is IN only, so it has no OUT value; bind it with an Out\\ or InOut\\ class to read it back."],
    ]);

    it('should not be able to read an out value when no rows ran', function (): void {
        $arrayDml = connect()->runMany('insert into batch_rows (id, code, qty) values (:id, :code, :qty)', []);

        expect(fn (): array => $arrayDml->out('anything'))->toThrow(UsageException::class, "No OUT bind is named 'anything'; the statement has none.");
    });
});

describe('failing rows', function (): void {
    it('reports every failing row in one exception', function (): void {
        $sql = 'insert into batch_rows (id, code, qty) values (:id, :code, :qty)';
        $rows = [
            ['id' => 1, 'code' => 'c1', 'qty' => 1],
            ['id' => 2, 'code' => 'c2', 'qty' => 2],
            ['id' => 3, 'code' => 'c3', 'qty' => 3],
            ['id' => 1, 'code' => 'c4', 'qty' => 4],
            ['id' => 5, 'code' => 'c5', 'qty' => 5],
            ['id' => 6, 'code' => null, 'qty' => 6],
            ['id' => 7, 'code' => 'c7', 'qty' => 7],
            ['id' => 8, 'code' => 'c8', 'qty' => -1],
        ];

        expect(fn (): ArrayDml => connect()->runMany($sql, $rows))->toThrow(function (ArrayDmlFailedException $arrayDmlFailedException) use ($sql): void {
            [$duplicateId, $missingCode, $negativeQty] = $arrayDmlFailedException->rows();

            expect($arrayDmlFailedException->getCode())->toBe(1)
                ->and($arrayDmlFailedException->sql())->toBe($sql)
                ->and($arrayDmlFailedException->getMessage())->toStartWith('3 of 8 rows failed; first: row 3: ORA-00001')
                ->and($duplicateId)->toMatchObject(['index' => 3, 'code' => 1])
                ->and($missingCode)->toMatchObject(['index' => 5, 'code' => 1400])
                ->and($negativeQty)->toMatchObject(['index' => 7, 'code' => 2290]);
        });
    });

    it('undoes only the failing call inside a transaction', function (): void {
        $rows = [['id' => 1, 'code' => 'c1', 'qty' => 1], ['id' => 1, 'code' => 'c2', 'qty' => 2]];
        $connection = connect();
        $connection->begin();
        $connection->run('insert into array_dml_marks (id) values (1)');

        expect(fn (): ArrayDml => $connection->runMany('insert into batch_rows (id, code, qty) values (:id, :code, :qty)', $rows))->toThrow(ArrayDmlFailedException::class)
            ->and($connection->select('select count(*) from batch_rows')->value())->toBe(0)
            ->and($connection->select('select count(*) from array_dml_marks')->value())->toBe(1);
    });
});
