<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Tests\Functional\Statement\RefCursorTest;

use Rajska\Oracle\Database\Binds\InOut;
use Rajska\Oracle\Database\Binds\Out;
use Rajska\Oracle\Database\Connection;
use Rajska\Oracle\Database\DataType\Type;
use Rajska\Oracle\Database\Exceptions\UnsupportedException;
use Rajska\Oracle\Database\Exceptions\UsageException;
use Rajska\Oracle\Database\Statement\Column;
use Rajska\Oracle\Database\Statement\Cursor;
use Rajska\Oracle\Database\Statement\Execution;
use Rajska\Oracle\Database\Statement\KeyCase;
use Rajska\Oracle\Database\Statement\NumberMode;
use Rajska\Oracle\Database\Statement\Options;
use Rajska\Oracle\Database\Statement\RowShape;
use Rajska\Oracle\Database\Statement\ValueMapping;
use Rajska\Oracle\Database\Tests\Functional\TestCase;

uses(TestCase::class);

beforeEach(function (): void {
    schema()->run('create table ref_categories (id number(10) primary key, name varchar2(50) not null)');
    schema()->run(<<<'SQL'
        create table ref_items (
            id number(10) primary key,
            category_id number(10) not null references ref_categories,
            name varchar2(100) not null,
            price number(10, 2) not null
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
        insert into ref_items (id, category_id, name, price)
        select level, mod(level - 1, 5) + 1, 'Item ' || lpad(level, 4, '0'), level * 1.25
          from dual
        connect by level <= 250
        SQL);
    schema()->run(<<<'SQL'
        create package ref_cursors as
            -- io_label gains a '!'.
            procedure report(
                p_limit number,
                io_label in out varchar2,
                o_items out sys_refcursor,
                o_categories out sys_refcursor,
                o_total out number
            );

            -- io_names holds the names of categories 1 and 2.
            procedure names(io_names in out sys_refcursor);

            -- Each category with a CURSOR() column of its first 4 items.
            function categories_with_items return sys_refcursor;
        end;
        SQL);
    schema()->run(<<<'SQL'
        create package body ref_cursors as
            procedure report(
                p_limit number,
                io_label in out varchar2,
                o_items out sys_refcursor,
                o_categories out sys_refcursor,
                o_total out number
            ) is
            begin
                io_label := io_label || '!';
                open o_items for select id, name, price from ref_items where id <= p_limit order by id;
                open o_categories for select id, name from ref_categories order by id;
                select count(*) into o_total from ref_items;
            end;

            procedure names(io_names in out sys_refcursor) is
            begin
                open io_names for select name from ref_categories where id <= 2 order by id;
            end;

            function categories_with_items return sys_refcursor is
                l_cursor sys_refcursor;
            begin
                open l_cursor for
                    select c.id, c.name,
                           cursor(select i.id, i.name, i.price from ref_items i
                                   where i.category_id = c.id and i.id <= 20 order by i.id) as items
                      from ref_categories c
                     order by c.id;
                return l_cursor;
            end;
        end;
        SQL);
});

describe('ref cursors', function (): void {
    it('should be able to read the ref cursors of a procedure next to its scalars', function (): void {
        $execution = report(connect());

        expect($execution)->toHaveOutValues(['io_label' => 'total!', 'o_total' => 250])
            ->and($execution->out('o_items')->cursor()->value())->toBe(1);
    });

    it('gives the same cursor every time a ref cursor is read', function (): void {
        $execution = report(connect());

        $items = $execution->out('o_items')->cursor();

        expect($execution->out('o_items')->cursor())->toBe($items);
    });

    it('should be able to read the ref cursor a procedure opened for an in out parameter', function (): void {
        $execution = connect()->procedure('ref_cursors.names', ['io_names' => new Out\RefCursor()]);

        $rows = $execution->out('io_names')->cursor()->all();

        expect($rows)->toBe([['NAME' => 'Plain'], ['NAME' => 'Ação']]);
    });

    it('should be able to read the ref cursor a block opened for an in out parameter', function (): void {
        $execution = connect()->run('begin ref_cursors.names(:io_names); end;', ['io_names' => new Out\RefCursor()]);

        $rows = $execution->out('io_names')->cursor()->all();

        expect($rows)->toBe([['NAME' => 'Plain'], ['NAME' => 'Ação']]);
    });

    it('should be able to read the ref cursors of one call interleaved', function (): void {
        $execution = connect()->procedure('ref_cursors.report', [
            'p_limit' => 3,
            'io_label' => new InOut\Varchar('total'),
            'o_items' => new Out\RefCursor(),
            'o_categories' => new Out\RefCursor(),
            'o_total' => new Out\Number(),
        ], new Options(fetchSize: 2));
        $items = $execution->out('o_items')->cursor();
        $categories = $execution->out('o_categories')->cursor();
        $items->getIterator()->current();

        $categoryRows = $categories->all();
        $otherItems = $items->all();

        expect($categoryRows)->toBe([['ID' => 1, 'NAME' => 'Plain'], ['ID' => 2, 'NAME' => 'Ação'], ['ID' => 3, 'NAME' => 'Café'], ['ID' => 4, 'NAME' => 'Straße'], ['ID' => 5, 'NAME' => '日本']])
            ->and($otherItems)->toBe([['ID' => 2, 'NAME' => 'Item 0002', 'PRICE' => '2.5'], ['ID' => 3, 'NAME' => 'Item 0003', 'PRICE' => '3.75']]);
    });

    it('should be able to read the ref cursor of a function as a cursor', function (): void {
        $categories = connect()->function('ref_cursors.categories_with_items')->refCursor();

        $category = $categories->first();

        expect($category)->toMatchArray(['ID' => 1, 'NAME' => 'Plain']);
    });

    it('should be able to read a ref cursor out value through value', function (): void {
        $execution = connect()->run('begin open :c for select 1 from dual; end;', ['c' => new Out\RefCursor()]);

        $cursor = $execution->out('c')->value();

        expect($cursor)->toBe($execution->out('c')->cursor());
    });

    it('should not be able to read a ref cursor or a scalar with the getter of the other', function (string $name, string $getter, string $message): void {
        $execution = connect()->run('begin open :c for select 1 from dual; :n := 5; end;', ['c' => new Out\RefCursor(), 'n' => new Out\Number()]);

        expect(static fn (): mixed => $execution->out($name)->$getter())->toThrow(UsageException::class, $message);
    })->with([
        'a cursor of a number' => ['n', 'cursor', "OUT bind 'n' holds int, not a Cursor. Read it with int()."],
        'an int of a ref cursor' => ['c', 'int', "OUT bind 'c' holds Rajska\\Oracle\\Database\\Statement\\Cursor, not an int. Read it with cursor()."],
    ]);

    it('should not be able to bind a cursor back to the server', function (): void {
        $connection = connect();
        $cursor = $connection->function('ref_cursors.categories_with_items')->refCursor();

        expect(fn (): Execution => $connection->run('declare c sys_refcursor := :c; begin null; end;', ['c' => $cursor]))
            ->toThrow(UnsupportedException::class, "Bind 'c': passing a Cursor back to the server is not supported yet; bind a REF CURSOR with Out\\RefCursor and let the server open it.");
    });
});

describe('nested cursors', function (): void {
    it('should be able to give them the options of the execution', function (): void {
        $options = new Options(
            fetchSize: 3,
            values: new ValueMapping(numbers: NumberMode::Float),
            rowShape: RowShape::List,
            keyCase: KeyCase::Lower,
        );
        $categories = connect()->function('ref_cursors.categories_with_items', options: $options)->refCursor();

        [$id, $name, $items] = $categories->getIterator()->current();

        assert($items instanceof Cursor);
        expect($categories->columns())->toEqual([
            new Column(name: 'id', type: Type::Number, nullable: false, precision: 10, scale: 0, maxSize: null, objectType: null, vectorDimensions: null, vectorFormat: null, sparse: false),
            new Column(name: 'name', type: Type::Varchar, nullable: false, precision: null, scale: null, maxSize: 50, objectType: null, vectorDimensions: null, vectorFormat: null, sparse: false),
            new Column(name: 'items', type: Type::RefCursor, nullable: true, precision: null, scale: null, maxSize: null, objectType: null, vectorDimensions: null, vectorFormat: null, sparse: false),
        ])
            ->and([$id, $name])->toBe([1, 'Plain'])
            ->and($items->all())->toBe([[1, 'Item 0001', 1.25], [6, 'Item 0006', 7.5], [11, 'Item 0011', 13.75], [16, 'Item 0016', 20]]);
    });

    it('should be able to read the nested cursor in the next row', function (): void {
        $row = connect()->select('select 1 as id, cursor(select level as n from dual connect by level <= 3) as levels from dual')->first();
        $levels = $row['LEVELS'] ?? null;
        assert($levels instanceof Cursor);

        $rows = $levels->all();

        expect($rows)->toBe([['N' => 1], ['N' => 2], ['N' => 3]]);
    });

    it('should be able to read the nested cursor in the first column of the next row', function (): void {
        $levels = connect()->select('select cursor(select level as n from dual connect by level <= 3) from dual')->value();
        assert($levels instanceof Cursor);

        $rows = $levels->all();

        expect($rows)->toBe([['N' => 1], ['N' => 2], ['N' => 3]]);
    });

    it('stops the parent serving rows once a one-row read returns a nested cursor', function (string $read): void {
        $parent = connect()->select('select cursor(select level as n from dual connect by level <= 3) as levels from dual connect by level <= 2');
        $parent->first();

        expect(static fn (): mixed => $parent->$read())->toThrow(UsageException::class, 'The Cursor is closed.');
    })->with(['all', 'first', 'value']);

    it('should not be able to read an unread nested cursor once its parent closes', function (): void {
        $parent = connect()->select(<<<'SQL'
            select c.id, cursor(select i.id from ref_items i where i.category_id = c.id and i.id <= 20 order by i.id) as items
              from ref_categories c
             order by c.id
            SQL);
        $items = $parent->all()[0]['ITEMS'];

        $parent->close();

        assert($items instanceof Cursor);
        expect(fn (): array => $items->all())->toThrow(UsageException::class, 'The Cursor this one is nested in is closed, which closed this one too.');
    });

    it('should not be able to read a nested cursor read part way once its parent closes', function (): void {
        $parent = connect()->select(<<<'SQL'
            select c.id, cursor(select i.id from ref_items i where i.category_id = c.id and i.id <= 20 order by i.id) as items
              from ref_categories c
             order by c.id
            SQL);
        $items = $parent->all()[0]['ITEMS'];
        assert($items instanceof Cursor);
        $items->getIterator()->current();

        $parent->close();

        expect(fn (): array => $items->all())->toThrow(UsageException::class, 'The Cursor this one is nested in is closed, which closed this one too.');
    });

    it('should not be able to read the nested cursor of a one-row read once its parent closes', function (): void {
        $parent = connect()->select('select cursor(select level as n from dual connect by level <= 3) as levels from dual');
        $levels = $parent->first()['LEVELS'] ?? null;

        $parent->close();

        assert($levels instanceof Cursor);
        expect(fn (): array => $levels->all())->toThrow(UsageException::class, 'The Cursor this one is nested in is closed, which closed this one too.');
    });

    it('frees the parent server cursor once the row and its nested cursor are destroyed', function (): void {
        $connection = connect(statementCacheSize: 0);
        $row = $connection->select('select 1 as first_keeps, cursor(select level as n from dual connect by level <= 3) as levels from dual')->first();
        $levels = $row['LEVELS'] ?? null;
        assert($levels instanceof Cursor);
        $levels->all();
        unset($levels);
        $openWhileHeld = $this->openCursors($connection, 'first_keeps');

        unset($row);

        expect($openWhileHeld)->toBe(1)
            ->and($this->openCursors($connection, 'first_keeps'))->toBe(0);
    });

    it('frees the server cursor at once when the next row holds no nested cursor', function (): void {
        $connection = connect(statementCacheSize: 0);
        $cursor = $connection->select('select 1 as frees_at_once from dual');

        $cursor->first();

        expect($this->openCursors($connection, 'frees_at_once'))->toBe(0);
    });

    it('frees the server cursor at once when the first column of the next row is not a nested cursor', function (): void {
        $connection = connect(statementCacheSize: 0);
        $cursor = $connection->select('select 1 as frees_at_once, cursor(select level as n from dual connect by level <= 3) as levels from dual');

        $cursor->value();

        expect($this->openCursors($connection, 'frees_at_once'))->toBe(0);
    });

    it('keeps the nested cursor of a one-row read readable when the same query runs again', function (): void {
        $connection = connect();
        $sql = 'select 1 as id, cursor(select level as n from dual connect by level <= 3) as levels from dual';
        $levels = $connection->select($sql)->first()['LEVELS'] ?? null;

        $connection->select($sql)->first();

        assert($levels instanceof Cursor);
        expect($levels->all())->toBe([['N' => 1], ['N' => 2], ['N' => 3]]);
    });
});

function report(Connection $connection): Execution
{
    return $connection->procedure('ref_cursors.report', [
        'p_limit' => 250,
        'io_label' => new InOut\Varchar('total'),
        'o_items' => new Out\RefCursor(),
        'o_categories' => new Out\RefCursor(),
        'o_total' => new Out\Number(),
    ]);
}
