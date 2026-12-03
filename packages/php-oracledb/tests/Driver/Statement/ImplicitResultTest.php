<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Tests\Driver\Statement\ImplicitResultTest;

use Rajska\Oracle\Database\Binds\Out;
use Rajska\Oracle\Database\Contracts\Driver\Response;
use Rajska\Oracle\Database\Exceptions\QueryException;
use Rajska\Oracle\Database\Statement\KeyCase;
use Rajska\Oracle\Database\Statement\NumberMode;
use Rajska\Oracle\Database\Statement\RowShape;
use Rajska\Oracle\Database\Statement\ValueMapping;
use Rajska\Oracle\Database\Tests\Driver\TestCase;

uses(TestCase::class);

beforeEach(function (): void {
    schema()->run('create table implicit_categories (id number(10) primary key, name varchar2(50) not null)');
    schema()->run(<<<'SQL'
        create table implicit_items (
            id number(10) primary key,
            category_id number(10) not null references implicit_categories,
            name varchar2(100) not null,
            price number(10, 2) not null
        )
        SQL);
    schema()->run(<<<'SQL'
        insert into implicit_categories (id, name)
        select 1, 'Plain' from dual union all
        select 2, 'Ação' from dual union all
        select 3, 'Café' from dual union all
        select 4, 'Straße' from dual union all
        select 5, '日本' from dual
        SQL);
    schema()->run(<<<'SQL'
        insert into implicit_items (id, category_id, name, price)
        select level, mod(level - 1, 5) + 1, 'Item ' || lpad(level, 4, '0'), level * 1.25
          from dual
        connect by level <= 10
        SQL);
    schema()->run(<<<'SQL'
        create procedure implicit_results(p_limit number) is
            l_items sys_refcursor;
            l_categories sys_refcursor;
        begin
            open l_items for select id, name, price from implicit_items where id <= p_limit order by id;
            dbms_sql.return_result(l_items);
            open l_categories for select id, name from implicit_categories order by id;
            dbms_sql.return_result(l_categories);
        end;
        SQL);
});

describe('implicit results', function (): void {
    it('should be able to read the implicit results of a block in order', function (): void {
        $execution = session()->execute('begin implicit_results(:n); end;', ['n' => 4], $this->options());

        [$items, $categories] = $execution->implicitResults();

        expect($execution->implicitResults())->toHaveCount(2)
            ->and($items->columns())->toBe([
                ['name' => 'ID', 'type' => 'number', 'nullable' => false, 'precision' => 10, 'scale' => 0, 'maxSize' => null, 'objectType' => null, 'vectorDimensions' => null, 'vectorFormat' => null, 'sparse' => false],
                ['name' => 'NAME', 'type' => 'varchar', 'nullable' => false, 'precision' => null, 'scale' => null, 'maxSize' => 100, 'objectType' => null, 'vectorDimensions' => null, 'vectorFormat' => null, 'sparse' => false],
                ['name' => 'PRICE', 'type' => 'number', 'nullable' => false, 'precision' => 10, 'scale' => 2, 'maxSize' => null, 'objectType' => null, 'vectorDimensions' => null, 'vectorFormat' => null, 'sparse' => false],
            ])
            ->and($categories->columns())->toBe([
                ['name' => 'ID', 'type' => 'number', 'nullable' => false, 'precision' => 10, 'scale' => 0, 'maxSize' => null, 'objectType' => null, 'vectorDimensions' => null, 'vectorFormat' => null, 'sparse' => false],
                ['name' => 'NAME', 'type' => 'varchar', 'nullable' => false, 'precision' => null, 'scale' => null, 'maxSize' => 50, 'objectType' => null, 'vectorDimensions' => null, 'vectorFormat' => null, 'sparse' => false],
            ]);
    });

    it('should be able to read the out values of a block next to its implicit results', function (): void {
        $execution = session()->execute(
            'begin implicit_results(:n); select count(*) into :total from implicit_items; end;',
            ['n' => 4, 'total' => new Out\Number()],
            $this->options(),
        );

        expect($execution->outValues())->toBe(['total' => [10]]);
    });

    it('should be able to read the implicit results interleaved', function (): void {
        [$items, $categories] = session()->execute('begin implicit_results(:n); end;', ['n' => 4], $this->options(fetchSize: 2))->implicitResults();
        $categories->fetchBatch();
        $items->fetchBatch();

        $categoryRows = $categories->fetchBatch();
        $itemRows = $items->fetchBatch();

        expect($categoryRows)->toBe([['ID' => 3, 'NAME' => 'Café'], ['ID' => 4, 'NAME' => 'Straße']])
            ->and($itemRows)->toBe([['ID' => 3, 'NAME' => 'Item 0003', 'PRICE' => '3.75'], ['ID' => 4, 'NAME' => 'Item 0004', 'PRICE' => 5]]);
    });

    it('should be able to read an implicit result after its execution is dropped', function (): void {
        $connection = session();
        $categories = $connection->execute('begin implicit_results(:n); end;', ['n' => 3], $this->options())->implicitResults()[1] ?? null;
        assert($categories !== null);

        $rows = $categories->fetchBatch();

        expect($rows)->toBe([['ID' => 1, 'NAME' => 'Plain'], ['ID' => 2, 'NAME' => 'Ação'], ['ID' => 3, 'NAME' => 'Café'], ['ID' => 4, 'NAME' => 'Straße'], ['ID' => 5, 'NAME' => '日本']])
            ->and($this->value($connection, 'select 1 from dual'))->toBe(1);
    });

    it('gives no implicit results for a statement without return result', function (string $sql, array $binds): void {
        /** @var array<string, mixed> $binds */
        $results = session()->execute($sql, $binds, $this->options())->implicitResults();

        expect($results)->toBeEmpty();
    })->with([
        'a block' => ['begin :x := 1; end;', ['x' => new Out\Number()]],
        'a query' => ['select id from implicit_categories', []],
        'a dml statement' => ['update implicit_categories set name = name where id = 0', []],
    ]);

    it('frees the implicit results of a block that raises after returning them', function (): void {
        $connection = session(statementCacheSize: 0);

        expect(fn (): Response => $connection->execute("begin implicit_results(3); raise_application_error(-20056, 'after the results'); end;", [], $this->options()))
            ->toThrow(function (QueryException $thrown): void {
                expect($thrown->getCode())->toBe(20056);
            })
            ->and($this->openCursors($connection, 'from implicit_'))->toBe(0);
    });

    it('frees an implicit result dropped unread', function (): void {
        $connection = session(statementCacheSize: 0);
        $execution = $connection->execute(
            'declare c sys_refcursor; begin open c for select id as dropped_unread from implicit_categories; dbms_sql.return_result(c); end;',
            [],
            $this->options(),
        );

        unset($execution);

        expect($this->openCursors($connection, 'dropped_unread'))->toBe(0);
    });

    it('should be able to give the implicit results the options of the execution', function (): void {
        $options = $this->options(
            fetchSize: 3,
            values: new ValueMapping(numbers: NumberMode::Float),
            rowShape: RowShape::List,
            keyCase: KeyCase::Lower,
        );
        [$items] = session()->execute('begin implicit_results(:n); end;', ['n' => 5], $options)->implicitResults();

        $rows = $items->fetchBatch();

        expect($items->columns())->toBe([
            ['name' => 'id', 'type' => 'number', 'nullable' => false, 'precision' => 10, 'scale' => 0, 'maxSize' => null, 'objectType' => null, 'vectorDimensions' => null, 'vectorFormat' => null, 'sparse' => false],
            ['name' => 'name', 'type' => 'varchar', 'nullable' => false, 'precision' => null, 'scale' => null, 'maxSize' => 100, 'objectType' => null, 'vectorDimensions' => null, 'vectorFormat' => null, 'sparse' => false],
            ['name' => 'price', 'type' => 'number', 'nullable' => false, 'precision' => 10, 'scale' => 2, 'maxSize' => null, 'objectType' => null, 'vectorDimensions' => null, 'vectorFormat' => null, 'sparse' => false],
        ])
            ->and($rows)->toBe([[1, 'Item 0001', 1.25], [2, 'Item 0002', 2.5], [3, 'Item 0003', 3.75]]);
    });
});
