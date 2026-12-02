<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Tests\Functional\Statement\RefCursorTest;

use Closure;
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

const THREE_LEVELS = 'cursor(select level as n from dual connect by level <= 3)';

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

    it('should be able to read the ref cursor the server opened for an in out parameter', function (Cursor $names): void {
        $rows = $names->all();

        expect($rows)->toBe([['NAME' => 'Plain'], ['NAME' => 'Ação']]);
    })->with([
        'a procedure call' => [fn (): Cursor => connect()->procedure('ref_cursors.names', ['io_names' => new Out\RefCursor()])->out('io_names')->cursor()],
        'an anonymous block' => [fn (): Cursor => connect()->run('begin ref_cursors.names(:io_names); end;', ['io_names' => new Out\RefCursor()])->out('io_names')->cursor()],
    ]);

    it('should be able to read the ref cursors of one call interleaved', function (): void {
        $execution = report(connect());
        $items = $execution->out('o_items')->cursor();
        $categories = $execution->out('O_CATEGORIES')->cursor();
        $ids = [];
        $names = [];

        foreach ($items as $item) {
            $ids[] = $item['ID'];
            if (\count($ids) === 1) {
                foreach ($categories as $category) {
                    $names[] = $category['NAME'];
                }
            }
        }

        expect($ids)->toBe(range(1, 250))
            ->and($names)->toBe(['Plain', 'Ação', 'Café', 'Straße', '日本']);
    });

    it('should be able to read the ref cursor of a function as a cursor', function (): void {
        $categories = connect()->function('ref_cursors.categories_with_items')->refCursor();
        $items = [];

        foreach ($categories as $category) {
            $name = $category['NAME'];
            $categoryItems = $category['ITEMS'];
            assert(\is_string($name) && $categoryItems instanceof Cursor);
            $items[$name] = array_column($categoryItems->all(), 'ID');
        }

        expect($items)->toBe(['Plain' => [1, 6, 11, 16], 'Ação' => [2, 7, 12, 17], 'Café' => [3, 8, 13, 18], 'Straße' => [4, 9, 14, 19], '日本' => [5, 10, 15, 20]]);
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
        expect(array_map(static fn (Column $column): string => $column->name, $categories->columns()))->toBe(['id', 'name', 'items'])
            ->and($categories->columns()[2]->type)->toBe(Type::RefCursor)
            ->and([$id, $name])->toBe([1, 'Plain'])
            ->and($items->all())->toBe([[1, 'Item 0001', 1.25], [6, 'Item 0006', 7.5], [11, 'Item 0011', 13.75], [16, 'Item 0016', 20]]);
    });

    it('should be able to read the nested cursor a one-row read returns', function (Cursor $levels): void {
        $rows = $levels->all();

        expect($rows)->toBe([['N' => 1], ['N' => 2], ['N' => 3]]);
    })->with([
        'the first row' => [fn (): mixed => connect()->select('select 1 as id, ' . THREE_LEVELS . ' as levels from dual')->first()['LEVELS'] ?? null],
        'the first value' => [fn (): mixed => connect()->select('select ' . THREE_LEVELS . ' from dual')->value()],
    ]);

    it('stops the parent serving rows once a one-row read returns a nested cursor', function (Closure $read): void {
        $parent = connect()->select('select ' . THREE_LEVELS . ' as levels from dual connect by level <= 2');
        $parent->first();

        expect(static fn (): mixed => $read($parent))->toThrow(UsageException::class, 'The Cursor is closed.');
    })->with([
        'a foreach' => [iterator_to_array(...)],
        'all the rows' => [static fn (Cursor $cursor): array => $cursor->all()],
        'the first row' => [static fn (Cursor $cursor): array | null => $cursor->first()],
        'the first value' => [static fn (Cursor $cursor): mixed => $cursor->value()],
    ]);

    it('should not be able to read a nested cursor once its parent closes', function (bool $started): void {
        $parent = connect()->select(<<<'SQL'
            select c.id, cursor(select i.id from ref_items i where i.category_id = c.id and i.id <= 20 order by i.id) as items
              from ref_categories c
             order by c.id
            SQL);
        $child = $parent->all()[0]['ITEMS'];
        assert($child instanceof Cursor);
        if ($started) {
            $child->getIterator()->current();
        }

        $parent->close();

        expect(fn (): array => $child->all())->toThrow(UsageException::class, 'The Cursor this one is nested in is closed, which closed this one too.');
    })->with(['a started nested cursor' => [true], 'an unread nested cursor' => [false]]);

    it('should not be able to read the nested cursor of a one-row read once its parent closes', function (): void {
        $parent = connect()->select('select ' . THREE_LEVELS . ' as levels from dual');
        $levels = $parent->first()['LEVELS'] ?? null;

        $parent->close();

        assert($levels instanceof Cursor);
        expect(fn (): array => $levels->all())->toThrow(UsageException::class, 'The Cursor this one is nested in is closed, which closed this one too.');
    });

    it('frees the parent server cursor once the row and its nested cursor are destroyed', function (): void {
        $connection = connect(statementCacheSize: 0);
        $row = $connection->select('select 1 as first_keeps, ' . THREE_LEVELS . ' as levels from dual')->first();
        $levels = $row['LEVELS'] ?? null;
        assert($levels instanceof Cursor);
        $levels->all();
        unset($levels);
        $openWhileHeld = $this->openCursors($connection, 'first_keeps');

        unset($row);

        expect($openWhileHeld)->toBe(1)
            ->and($this->openCursors($connection, 'first_keeps'))->toBe(0);
    });

    it('frees the server cursor at once when a one-row read returns no nested cursor', function (string $sql, string $read): void {
        $connection = connect(statementCacheSize: 0);
        $cursor = $connection->select($sql);

        $cursor->$read();

        expect($this->openCursors($connection, 'frees_at_once'))->toBe(0);
    })->with([
        'the first row of a row without one' => ['select 1 as frees_at_once from dual', 'first'],
        'the first value of another column' => ['select 1 as frees_at_once, ' . THREE_LEVELS . ' as levels from dual', 'value'],
    ]);

    it('keeps the nested cursor of a one-row read readable when the same query runs again', function (): void {
        $connection = connect();
        $sql = 'select 1 as id, ' . THREE_LEVELS . ' as levels from dual';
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
