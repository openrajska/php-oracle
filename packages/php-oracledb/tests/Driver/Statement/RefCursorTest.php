<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Tests\Driver\Statement\RefCursorTest;

use Rajska\Oracle\Database\Binds\Out;
use Rajska\Oracle\Database\Contracts\Driver\Cursor;
use Rajska\Oracle\Database\Exceptions\QueryException;
use Rajska\Oracle\Database\Exceptions\UsageException;
use Rajska\Oracle\Database\Statement\KeyCase;
use Rajska\Oracle\Database\Statement\NumberMode;
use Rajska\Oracle\Database\Statement\RowShape;
use Rajska\Oracle\Database\Statement\TemporalMode;
use Rajska\Oracle\Database\Statement\ValueMapping;
use Rajska\Oracle\Database\Tests\Driver\TestCase;

uses(TestCase::class);

beforeEach(function (): void {
    schema()->run('create table ref_categories (id number(10) primary key, name varchar2(50) not null)');
    schema()->run(<<<'SQL'
        create table ref_items (
            id number(10) primary key,
            category_id number(10) not null references ref_categories,
            name varchar2(100) not null,
            price number(10, 2) not null,
            created_at date not null
        )
        SQL);
    schema()->run(<<<'SQL'
        insert into ref_categories (id, name)
        select 1, 'Plain' from dual union all
        select 2, 'Ação' from dual union all
        select 3, 'Café' from dual union all
        select 4, 'Straße' from dual union all
        select 5, '日本' from dual
        SQL);
    schema()->run(<<<'SQL'
        insert into ref_items (id, category_id, name, price, created_at)
        select level, mod(level - 1, 5) + 1, 'Item ' || lpad(level, 4, '0'), level * 1.25, date '2026-01-01' + (level - 1) / 24
          from dual
        connect by level <= 20
        SQL);
    schema()->run(<<<'SQL'
        create package ref_cursors as
            type item_cursor is ref cursor return ref_items%rowtype;

            function items(p_limit number) return sys_refcursor;

            procedure typed_cursor(p_limit number, o_items out item_cursor);

            procedure two_cursors(p_limit number, o_items out sys_refcursor, o_categories out sys_refcursor, o_total out number);

            function categories_with_items return sys_refcursor;
        end;
        SQL);
    schema()->run(<<<'SQL'
        create package body ref_cursors as
            function items(p_limit number) return sys_refcursor is
                l_cursor sys_refcursor;
            begin
                open l_cursor for select id, category_id, name, price, created_at from ref_items where id <= p_limit order by id;
                return l_cursor;
            end;

            procedure typed_cursor(p_limit number, o_items out item_cursor) is
            begin
                open o_items for select * from ref_items where id <= p_limit order by id;
            end;

            procedure two_cursors(p_limit number, o_items out sys_refcursor, o_categories out sys_refcursor, o_total out number) is
            begin
                open o_items for select id, name, price, created_at from ref_items where id <= p_limit order by id;
                open o_categories for select id, name from ref_categories order by id;
                select count(*) into o_total from ref_items;
            end;

            function categories_with_items return sys_refcursor is
                l_cursor sys_refcursor;
            begin
                open l_cursor for
                    select c.id, c.name,
                           cursor(select i.id, i.name, i.price from ref_items i where i.category_id = c.id order by i.id) as items
                      from ref_categories c
                     order by c.id;
                return l_cursor;
            end;
        end;
        SQL);
});

describe('ref cursors', function (): void {
    it('should be able to read a ref cursor from an out bind', function (): void {
        $cursor = session()->execute(
            'begin open :o for select id, name, price from ref_items where id <= :n order by id; end;',
            ['o' => new Out\RefCursor(), 'n' => 3],
            $this->options(),
        )->outValues()['o'][0] ?? null;
        assert($cursor instanceof Cursor);

        $rows = $cursor->fetchBatch();

        expect($rows)->toBe([
            ['ID' => 1, 'NAME' => 'Item 0001', 'PRICE' => '1.25'],
            ['ID' => 2, 'NAME' => 'Item 0002', 'PRICE' => '2.5'],
            ['ID' => 3, 'NAME' => 'Item 0003', 'PRICE' => '3.75'],
        ]);
    });

    it('should be able to describe the columns of a ref cursor a function returns', function (): void {
        $cursor = session()->execute('begin :o := ref_cursors.categories_with_items; end;', ['o' => new Out\RefCursor()], $this->options())->outValues()['o'][0] ?? null;
        assert($cursor instanceof Cursor);

        $columns = $cursor->columns();

        expect($columns)->toBe([
            ['name' => 'ID', 'type' => 'number', 'nullable' => false, 'precision' => 10, 'scale' => 0, 'maxSize' => null, 'objectType' => null, 'vectorDimensions' => null, 'vectorFormat' => null, 'sparse' => false],
            ['name' => 'NAME', 'type' => 'varchar', 'nullable' => false, 'precision' => null, 'scale' => null, 'maxSize' => 50, 'objectType' => null, 'vectorDimensions' => null, 'vectorFormat' => null, 'sparse' => false],
            ['name' => 'ITEMS', 'type' => 'refCursor', 'nullable' => true, 'precision' => null, 'scale' => null, 'maxSize' => null, 'objectType' => null, 'vectorDimensions' => null, 'vectorFormat' => null, 'sparse' => false],
        ]);
    });

    it('should be able to read the dates of a ref cursor a function returns', function (): void {
        [$first, $second] = inTimeZone('UTC', function (): array {
            $cursor = session()->execute(
                'begin :o := ref_cursors.items(2); end;',
                ['o' => new Out\RefCursor()],
                $this->options(values: new ValueMapping(temporals: TemporalMode::Object)),
            )->outValues()['o'][0] ?? null;
            assert($cursor instanceof Cursor);

            return $cursor->fetchBatch();
        });

        expect(temporalText($first['CREATED_AT']))->toBe('+2026-01-01 00:00:00.000000 UTC')
            ->and(temporalText($second['CREATED_AT']))->toBe('+2026-01-01 01:00:00.000000 UTC');
    });

    it('should be able to read the dates of a strongly typed ref cursor as text', function (): void {
        [$first, $second] = inTimeZone('UTC', function (): array {
            $cursor = session()->execute(
                'begin ref_cursors.typed_cursor(2, :o); end;',
                ['o' => new Out\RefCursor()],
                $this->options(values: new ValueMapping(temporals: TemporalMode::String)),
            )->outValues()['o'][0] ?? null;
            assert($cursor instanceof Cursor);

            return $cursor->fetchBatch();
        });

        expect($first['CREATED_AT'])->toBe('2026-01-01 00:00:00')
            ->and($second['CREATED_AT'])->toBe('2026-01-01 01:00:00');
    });

    it('should be able to read the dates of one ref cursor among several out binds', function (): void {
        [$first, $second] = inTimeZone('UTC', function (): array {
            $cursor = session()->execute(
                'begin ref_cursors.two_cursors(2, :items, :categories, :total); end;',
                ['items' => new Out\RefCursor(), 'categories' => new Out\RefCursor(), 'total' => new Out\Number()],
                $this->options(values: new ValueMapping(temporals: TemporalMode::Object)),
            )->outValues()['items'][0] ?? null;
            assert($cursor instanceof Cursor);

            return $cursor->fetchBatch();
        });

        expect(temporalText($first['CREATED_AT']))->toBe('+2026-01-01 00:00:00.000000 UTC')
            ->and(temporalText($second['CREATED_AT']))->toBe('+2026-01-01 01:00:00.000000 UTC');
    });

    it('should not be able to read a ref cursor the block never opened', function (): void {
        $connection = session();
        $cursor = $connection->execute('declare c sys_refcursor; begin :o := c; end;', ['o' => new Out\RefCursor()], $this->options())->outValues()['o'][0] ?? null;
        assert($cursor instanceof Cursor);

        expect(fn (): array => $cursor->fetchBatch())->toThrow(function (QueryException $thrown): void {
            expect($thrown->getCode())->toBe(1001)
                ->and($thrown->getMessage())->toStartWith('ORA-01001');
        })
            ->and($this->value($connection, 'select 1 from dual'))->toBe(1);
    });

    it('should be able to describe the columns of an empty ref cursor', function (): void {
        $cursor = session()->execute(
            'begin open :o for select id, name from ref_categories where 1 = 0; end;',
            ['o' => new Out\RefCursor()],
            $this->options(),
        )->outValues()['o'][0] ?? null;
        assert($cursor instanceof Cursor);

        $columns = $cursor->columns();

        expect($columns)->toBe([
            ['name' => 'ID', 'type' => 'number', 'nullable' => false, 'precision' => 10, 'scale' => 0, 'maxSize' => null, 'objectType' => null, 'vectorDimensions' => null, 'vectorFormat' => null, 'sparse' => false],
            ['name' => 'NAME', 'type' => 'varchar', 'nullable' => false, 'precision' => null, 'scale' => null, 'maxSize' => 50, 'objectType' => null, 'vectorDimensions' => null, 'vectorFormat' => null, 'sparse' => false],
        ]);
    });

    it('gives no rows again from an empty ref cursor read to its end', function (): void {
        $cursor = session()->execute(
            'begin open :o for select id, name from ref_categories where 1 = 0; end;',
            ['o' => new Out\RefCursor()],
            $this->options(),
        )->outValues()['o'][0] ?? null;
        assert($cursor instanceof Cursor);
        $cursor->fetchBatch();

        $rows = $cursor->fetchBatch();

        expect($rows)->toBeEmpty();
    });

    it('frees a ref cursor dropped unread', function (): void {
        $connection = session(statementCacheSize: 0);
        $execution = $connection->execute('begin open :o for select id as dropped_unread from ref_categories; end;', ['o' => new Out\RefCursor()], $this->options());

        unset($execution);

        expect($this->openCursors($connection, 'dropped_unread'))->toBe(0);
    });

    it('should be able to give a ref cursor the options of its execution', function (): void {
        $options = $this->options(
            fetchSize: 3,
            values: new ValueMapping(numbers: NumberMode::Float),
            rowShape: RowShape::List,
            keyCase: KeyCase::Lower,
        );
        $categories = session()->execute('begin :o := ref_cursors.categories_with_items; end;', ['o' => new Out\RefCursor()], $options)->outValues()['o'][0] ?? null;
        assert($categories instanceof Cursor);

        $rows = $categories->fetchBatch();

        expect($categories->columns())->toBe([
            ['name' => 'id', 'type' => 'number', 'nullable' => false, 'precision' => 10, 'scale' => 0, 'maxSize' => null, 'objectType' => null, 'vectorDimensions' => null, 'vectorFormat' => null, 'sparse' => false],
            ['name' => 'name', 'type' => 'varchar', 'nullable' => false, 'precision' => null, 'scale' => null, 'maxSize' => 50, 'objectType' => null, 'vectorDimensions' => null, 'vectorFormat' => null, 'sparse' => false],
            ['name' => 'items', 'type' => 'refCursor', 'nullable' => true, 'precision' => null, 'scale' => null, 'maxSize' => null, 'objectType' => null, 'vectorDimensions' => null, 'vectorFormat' => null, 'sparse' => false],
        ])
            ->and($rows)->toHaveCount(3)
            ->and($rows[0])->toMatchArray([0 => 1, 1 => 'Plain']);
    });
});

describe('nested cursors', function (): void {
    it('should be able to read nested cursors after the parent is read to its end', function (): void {
        $parent = $this->cursor(session(), <<<'SQL'
            select c.id, c.name,
                   cursor(select i.id, i.price from ref_items i
                           where i.category_id = c.id order by i.id) as items
              from ref_categories c
             order by c.id
            SQL, options: $this->options(fetchSize: 2));
        [$plain] = $parent->fetchBatch();
        $parent->fetchBatch();
        [$japanese] = $parent->fetchBatch();
        $parent->fetchBatch();
        assert($plain['ITEMS'] instanceof Cursor && $japanese['ITEMS'] instanceof Cursor);

        $plainItems = $plain['ITEMS']->fetchBatch();
        $japaneseItems = $japanese['ITEMS']->fetchBatch();

        expect($plainItems)->toBe([['ID' => 1, 'PRICE' => '1.25'], ['ID' => 6, 'PRICE' => '7.5']])
            ->and($japaneseItems)->toBe([['ID' => 5, 'PRICE' => '6.25'], ['ID' => 10, 'PRICE' => '12.5']]);
    });

    it('should not be able to read an unread nested cursor once its parent closes', function (string $read): void {
        $connection = session();
        $sql = 'select c.id, cursor(select i.id from ref_items i where i.category_id = c.id order by i.id) as items from ref_categories c order by c.id';
        $parent = $this->cursor($connection, $sql);
        $items = $parent->fetchBatch()[1]['ITEMS'] ?? null;
        assert($items instanceof Cursor);

        $parent->close();

        expect(fn (): mixed => $items->$read())->toThrow(function (UsageException $thrown) use ($sql): void {
            expect($thrown->getMessage())->toBe('The Cursor this one is nested in is closed, which closed this one too.')
                ->and($thrown->sql())->toBe($sql);
        })
            ->and($this->value($connection, 'select 1 from dual'))->toBe(1);
    })->with(['fetchBatch', 'columns']);

    it('should not be able to read a nested cursor read part way once its parent closes', function (string $read): void {
        $connection = session();
        $sql = 'select c.id, cursor(select i.id from ref_items i where i.category_id = c.id order by i.id) as items from ref_categories c order by c.id';
        $parent = $this->cursor($connection, $sql);
        $items = $parent->fetchBatch()[0]['ITEMS'] ?? null;
        assert($items instanceof Cursor);
        $items->fetchBatch();

        $parent->close();

        expect(fn (): mixed => $items->$read())->toThrow(function (UsageException $thrown) use ($sql): void {
            expect($thrown->getMessage())->toBe('The Cursor this one is nested in is closed, which closed this one too.')
                ->and($thrown->sql())->toBe($sql);
        })
            ->and($this->value($connection, 'select 1 from dual'))->toBe(1);
    })->with(['fetchBatch', 'columns']);

    it('keeps its parent open after the parent object is dropped', function (): void {
        $connection = session(...$this->ownPool(), statementCacheSize: 0);
        $parent = $this->cursor($connection, 'select c.id, cursor(select i.id from ref_items i where i.category_id = c.id order by i.id) as items from ref_categories c order by c.id');
        $items = $parent->fetchBatch()[2]['ITEMS'] ?? null;
        assert($items instanceof Cursor);
        unset($parent);
        // A Round trip that would carry the parent's close.
        $this->value($connection, 'select 1 from dual');

        $rows = $items->fetchBatch();

        expect($rows)->toBe([['ID' => 3], ['ID' => 8], ['ID' => 13], ['ID' => 18]]);
    });

    it('should be able to give a nested cursor the options of its execution', function (): void {
        $options = $this->options(
            fetchSize: 3,
            values: new ValueMapping(numbers: NumberMode::Float),
            rowShape: RowShape::List,
            keyCase: KeyCase::Lower,
        );
        $categories = session()->execute('begin :o := ref_cursors.categories_with_items; end;', ['o' => new Out\RefCursor()], $options)->outValues()['o'][0] ?? null;
        assert($categories instanceof Cursor);
        $items = $categories->fetchBatch()[0][2] ?? null;
        assert($items instanceof Cursor);

        $rows = $items->fetchBatch();

        expect($items->columns())->toBe([
            ['name' => 'id', 'type' => 'number', 'nullable' => false, 'precision' => 10, 'scale' => 0, 'maxSize' => null, 'objectType' => null, 'vectorDimensions' => null, 'vectorFormat' => null, 'sparse' => false],
            ['name' => 'name', 'type' => 'varchar', 'nullable' => false, 'precision' => null, 'scale' => null, 'maxSize' => 100, 'objectType' => null, 'vectorDimensions' => null, 'vectorFormat' => null, 'sparse' => false],
            ['name' => 'price', 'type' => 'number', 'nullable' => false, 'precision' => 10, 'scale' => 2, 'maxSize' => null, 'objectType' => null, 'vectorDimensions' => null, 'vectorFormat' => null, 'sparse' => false],
        ])
            ->and($rows)->toBe([[1, 'Item 0001', 1.25], [6, 'Item 0006', 7.5], [11, 'Item 0011', 13.75]]);
    });

    it('frees a nested cursor dropped unread', function (): void {
        $connection = session(statementCacheSize: 0);
        $rows = $this->cursor($connection, 'select c.id, cursor(select id as dropped_unread from ref_categories) as items from ref_categories c')->fetchBatch();

        unset($rows);

        expect($this->openCursors($connection, 'dropped_unread'))->toBe(0);
    });
});
