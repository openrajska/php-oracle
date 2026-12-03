<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Tests\Functional\Statement\ImplicitResultTest;

use Rajska\Oracle\Database\Binds\Out;
use Rajska\Oracle\Database\DataType\Type;
use Rajska\Oracle\Database\Statement\Column;
use Rajska\Oracle\Database\Statement\KeyCase;
use Rajska\Oracle\Database\Statement\NumberMode;
use Rajska\Oracle\Database\Statement\Options;
use Rajska\Oracle\Database\Statement\RowShape;
use Rajska\Oracle\Database\Statement\ValueMapping;
use Rajska\Oracle\Database\Tests\Functional\TestCase;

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
        $execution = connect()->run('begin implicit_results(:n); end;', ['n' => 2]);

        [$items, $categories] = $execution->results();

        expect($execution->results())->toHaveCount(2)
            ->and($items->all())->toBe([['ID' => 1, 'NAME' => 'Item 0001', 'PRICE' => '1.25'], ['ID' => 2, 'NAME' => 'Item 0002', 'PRICE' => '2.5']])
            ->and($categories->all())->toBe([['ID' => 1, 'NAME' => 'Plain'], ['ID' => 2, 'NAME' => 'Ação'], ['ID' => 3, 'NAME' => 'Café'], ['ID' => 4, 'NAME' => 'Straße'], ['ID' => 5, 'NAME' => '日本']]);
    });

    it('should be able to read the out values of a block next to its implicit results', function (): void {
        $execution = connect()->run(
            'begin implicit_results(:n); select count(*) into :total from implicit_items; end;',
            ['n' => 2, 'total' => new Out\Number()],
        );

        expect($execution)->toHaveOutValues(['total' => 10]);
    });

    it('gives the same implicit results every time they are read', function (): void {
        $execution = connect()->procedure('implicit_results', ['p_limit' => 2]);

        $results = $execution->results();

        expect($execution->results())->toBe($results);
    });

    it('should be able to read the implicit results in any order', function (): void {
        [$items, $categories] = connect()->procedure('implicit_results', ['p_limit' => 2], new Options(fetchSize: 2))->results();

        $categoryRows = $categories->all();

        expect($categoryRows)->toBe([['ID' => 1, 'NAME' => 'Plain'], ['ID' => 2, 'NAME' => 'Ação'], ['ID' => 3, 'NAME' => 'Café'], ['ID' => 4, 'NAME' => 'Straße'], ['ID' => 5, 'NAME' => '日本']])
            ->and($items->all())->toBe([['ID' => 1, 'NAME' => 'Item 0001', 'PRICE' => '1.25'], ['ID' => 2, 'NAME' => 'Item 0002', 'PRICE' => '2.5']]);
    });

    it('should be able to give the implicit results the options of the execution', function (): void {
        $options = new Options(
            fetchSize: 3,
            values: new ValueMapping(numbers: NumberMode::Float),
            rowShape: RowShape::List,
            keyCase: KeyCase::Lower,
        );
        [$items] = connect()->procedure('implicit_results', ['p_limit' => 7], $options)->results();

        $rows = $items->all();

        expect($items->columns())->toEqual([
            new Column(name: 'id', type: Type::Number, nullable: false, precision: 10, scale: 0, maxSize: null, objectType: null, vectorDimensions: null, vectorFormat: null, sparse: false),
            new Column(name: 'name', type: Type::Varchar, nullable: false, precision: null, scale: null, maxSize: 100, objectType: null, vectorDimensions: null, vectorFormat: null, sparse: false),
            new Column(name: 'price', type: Type::Number, nullable: false, precision: 10, scale: 2, maxSize: null, objectType: null, vectorDimensions: null, vectorFormat: null, sparse: false),
        ])
            ->and($rows)->toBe([[1, 'Item 0001', 1.25], [2, 'Item 0002', 2.5], [3, 'Item 0003', 3.75], [4, 'Item 0004', 5], [5, 'Item 0005', 6.25], [6, 'Item 0006', 7.5], [7, 'Item 0007', 8.75]]);
    });
});
