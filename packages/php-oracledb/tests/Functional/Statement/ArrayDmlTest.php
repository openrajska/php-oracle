<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Tests\Functional\Statement\ArrayDmlTest;

use Rajska\Oracle\Database\Binds\Out;
use Rajska\Oracle\Database\Exceptions\ArrayDmlFailedException;
use Rajska\Oracle\Database\Exceptions\RowFailure;
use Rajska\Oracle\Database\Exceptions\UsageException;
use Rajska\Oracle\Database\Statement\ArrayDml;
use Rajska\Oracle\Database\Statement\OutValue;
use Rajska\Oracle\Database\Tests\Functional\TestCase;

uses(TestCase::class);

const INSERT = 'insert into batch_rows (id, code, qty) values (:id, :code, :qty)';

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
        $arrayDml = connect()->runMany(INSERT, rows(3));

        expect($arrayDml->affected())->toBe(3)
            ->and($arrayDml)->toHaveCount(3);
    });

    it('should be able to commit the rows under autocommit', function (): void {
        connect()->runMany(INSERT, rows(3));

        expect('batch_rows')->toHaveRowCount(3);
    });

    it('should be able to sum the rows every bind row touched', function (): void {
        $connection = connect();
        $connection->runMany(INSERT, rows(3));

        $arrayDml = $connection->runMany('update batch_rows set qty = 0 where id >= :low', [['low' => 2], ['low' => 1]]);

        expect($arrayDml)->toHaveCount(2)
            ->and($arrayDml->affected())->toBe(5);
    });

    it('should be able to run no rows', function (): void {
        $arrayDml = connect()->runMany(INSERT, []);

        expect($arrayDml)->toBeEmpty()
            ->and($arrayDml->affected())->toBe(0);
    });
});

describe('out values', function (): void {
    it('should be able to read one value per row in order from returning into', function (): void {
        $connection = connect();
        $connection->runMany(INSERT, rows(3));

        $arrayDml = $connection->runMany('update batch_rows set qty = qty + 1 where id >= :low returning id into :ids', [
            ['low' => 3, 'ids' => new Out\Number()],
            ['low' => 9, 'ids' => new Out\Number()],
        ]);

        expect(array_map(static fn (OutValue $value): array => $value->list(), $arrayDml->out('IDS')))->toBe([[3], []]);
    });

    it('should be able to read one value per row in order from a block', function (): void {
        $arrayDml = connect()->runMany('begin :label := :prefix || :n; end;', [
            ['n' => 1, 'prefix' => 'a', 'label' => new Out\Varchar()],
            ['n' => 2, 'prefix' => 'b', 'label' => new Out\Varchar()],
        ]);

        expect(array_map(static fn (OutValue $value): string | null => $value->string(), $arrayDml->out('label')))->toBe(['a1', 'b2']);
    });

    it('should not be able to read a name that has no out value', function (string $name, string $message): void {
        $arrayDml = connect()->runMany('begin :label := :prefix; end;', [['prefix' => 'a', 'label' => new Out\Varchar()]]);

        expect(fn (): array => $arrayDml->out($name))->toThrow(UsageException::class, $message);
    })->with([
        'an unknown name' => ['missing', "No OUT bind is named 'missing'; they are 'label'."],
        'an in only name' => ['PREFIX', "Bind 'prefix' is IN only, so it has no OUT value; bind it with an Out\\ or InOut\\ class to read it back."],
    ]);

    it('should not be able to read an out value when no rows ran', function (): void {
        $arrayDml = connect()->runMany(INSERT, []);

        expect(fn (): array => $arrayDml->out('anything'))->toThrow(UsageException::class, "No OUT bind is named 'anything'; the statement has none.");
    });
});

describe('failing rows', function (): void {
    it('reports every failing row in one exception', function (): void {
        $connection = connect();
        $rows = rows(8);
        $rows[3]['id'] = 1;
        $rows[5]['code'] = null;
        $rows[7]['qty'] = -1;

        expect(fn (): ArrayDml => $connection->runMany(INSERT, $rows))->toThrow(function (ArrayDmlFailedException $arrayDmlFailedException): void {
            expect($arrayDmlFailedException->getCode())->toBe(1)
                ->and($arrayDmlFailedException->sql())->toBe(INSERT)
                ->and($arrayDmlFailedException->getMessage())->toStartWith('3 of 8 rows failed; first: row 3: ORA-00001')
                ->and(array_map(static fn (RowFailure $row): array => [$row->index, $row->code], $arrayDmlFailedException->rows()))->toBe([[3, 1], [5, 1400], [7, 2290]]);
        });
    });

    it('undoes only the failing call inside a transaction', function (): void {
        $rows = rows(2);
        $rows[1]['id'] = 1;
        $connection = connect();
        $connection->begin();
        $connection->run('insert into array_dml_marks (id) values (1)');

        expect(fn (): ArrayDml => $connection->runMany(INSERT, $rows))->toThrow(ArrayDmlFailedException::class)
            ->and($connection->select('select count(*) from batch_rows')->value())->toBe(0)
            ->and($connection->select('select count(*) from array_dml_marks')->value())->toBe(1);
    });
});

/**
 * @return list<array{id: int, code: string|null, qty: int}>
 */
function rows(int $count): array
{
    return array_map(static fn (int $id): array => ['id' => $id, 'code' => "c$id", 'qty' => $id], range(1, $count));
}
