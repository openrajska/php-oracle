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

    $this->connection = $this->connect();
});

/**
 * @return iterable<string, array{Closure(Connection): Cursor}>
 */
dataset('in out ref cursor calls', function () {
    yield 'procedure()' => [static fn (Connection $connection): Cursor => $connection->procedure('ref_cursors.names', ['io_names' => new Out\RefCursor()])->out('io_names')->cursor()];
    yield 'run()' => [static fn (Connection $connection): Cursor => $connection->run('begin ref_cursors.names(:io_names); end;', ['io_names' => new Out\RefCursor()])->out('io_names')->cursor()];
});

/**
 * @return iterable<string, array{Closure(Execution): mixed, string}>
 */
dataset('cursorGetterMistakes', function () {
    yield 'cursor() of a NUMBER' => [
        static fn (Execution $execution): Cursor => $execution->out('n')->cursor(),
        "OUT bind 'n' holds int, not a Cursor. Read it with int().",
    ];
    yield 'int() of a REF CURSOR' => [
        static fn (Execution $execution): int | null => $execution->out('c')->int(),
        "OUT bind 'c' holds Rajska\\Oracle\\Database\\Statement\\Cursor, not an int. Read it with cursor().",
    ];
});

/**
 * A one-row read of a query whose row holds a nested Cursor of three rows,
 * and that Cursor taken from what the read returns.
 *
 * @return iterable<string, array{Closure(Connection): mixed}>
 */
dataset('one-row reads', function () {
    yield 'first()' => [static fn (Connection $connection): mixed => $connection->select('select 1 as id, ' . THREE_LEVELS . ' as levels from dual')->first()['LEVELS'] ?? null];
    yield 'value()' => [static fn (Connection $connection): mixed => $connection->select('select ' . THREE_LEVELS . ' from dual')->value()];
});

/**
 * @return iterable<string, array{Closure(Cursor): mixed}>
 */
dataset('reads of rows', function () {
    yield 'foreach' => [iterator_to_array(...)];
    yield 'all()' => [static fn (Cursor $cursor): array => $cursor->all()];
    yield 'first()' => [static fn (Cursor $cursor): array | null => $cursor->first()];
    yield 'value()' => [static fn (Cursor $cursor): mixed => $cursor->value()];
});

/**
 * @return iterable<string, array{string, Closure(Cursor): mixed}>
 */
dataset('one-row reads that return no nested cursor', function () {
    yield 'first() of a row without one' => ['select 1 as frees_at_once from dual', static fn (Cursor $cursor): array | null => $cursor->first()];
    yield 'value() of another column' => ['select 1 as frees_at_once, ' . THREE_LEVELS . ' as levels from dual', static fn (Cursor $cursor): mixed => $cursor->value()];
});

describe('ref cursors', function (): void {
    it('gives the ref cursors of a procedure as cursors next to its scalars', function (): void {
        $execution = report($this->connection);

        $items = $execution->out('o_items')->cursor();

        expect($execution->out('o_items')->cursor())->toBe($items)
            ->and($execution->out('io_label')->string())->toBe('total!')
            ->and($execution->out('o_total')->int())->toBe(250);
    });

    it('gives the ref cursor the server opened for an in out parameter', function (Closure $call): void {
        $cursor = nested($call($this->connection));

        expect($cursor->all())->toBe([['NAME' => 'Plain'], ['NAME' => 'Ação']]);
    })->with('in out ref cursor calls');

    it('reads the ref cursors of one call interleaved', function (): void {
        $execution = report($this->connection);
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

    it('gives the ref cursor of a function as a cursor', function (): void {
        $categories = $this->connection->function('ref_cursors.categories_with_items')->refCursor();

        $items = [];
        foreach ($categories as $category) {
            $name = $category['NAME'];
            assert(\is_string($name));
            $items[$name] = array_column(nested($category['ITEMS'])->all(), 'ID');
        }

        expect($items)->toBe(['Plain' => [1, 6, 11, 16], 'Ação' => [2, 7, 12, 17], 'Café' => [3, 8, 13, 18], 'Straße' => [4, 9, 14, 19], '日本' => [5, 10, 15, 20]]);
    });

    it('reads a ref cursor out value as a cursor through value', function (): void {
        $execution = $this->connection->run('begin open :c for select 1 from dual; end;', ['c' => new Out\RefCursor()]);

        $cursor = $execution->out('c')->value();

        expect(nested($cursor)->value())->toBe(1);
    });

    it('names the right getter when read with the wrong one', function (Closure $read, string $message): void {
        $execution = $this->connection->run('begin open :c for select 1 from dual; :n := 5; end;', [
            'c' => new Out\RefCursor(),
            'n' => new Out\Number(),
        ]);

        $call = static fn (): mixed => $read($execution);

        expect($call)->toThrow(UsageException::class, $message);
    })->with('cursorGetterMistakes');

    it('fails before any round trip when a cursor is bound back to the server', function (): void {
        $sid = $this->sid($this->connection);
        $cursor = $this->connection->function('ref_cursors.categories_with_items')->refCursor();

        $trips = roundTrips($sid, function () use ($cursor): void {
            expect(fn () => $this->connection->run('declare c sys_refcursor := :c; begin null; end;', ['c' => $cursor]))
                ->toThrow(UnsupportedException::class, "Bind 'c': passing a Cursor back to the server is not supported yet; bind a REF CURSOR with Out\\RefCursor and let the server open it.");
        });

        expect($trips)->toBe(0);
    });
});

describe('nested cursors', function (): void {
    it('gives them the options of the execution', function (): void {
        $options = new Options(
            fetchSize: 3,
            values: new ValueMapping(numbers: NumberMode::Float),
            rowShape: RowShape::List,
            keyCase: KeyCase::Lower,
        );

        $categories = $this->connection->function('ref_cursors.categories_with_items', options: $options)->refCursor();

        [$id, $name, $items] = $categories->getIterator()->current();
        expect(array_map(static fn (Column $column): string => $column->name, $categories->columns()))->toBe(['id', 'name', 'items'])
            ->and($categories->columns()[2]->type)->toBe(Type::RefCursor)
            ->and([$id, $name])->toBe([1, 'Plain'])
            ->and(nested($items)->all())->toBe([[1, 'Item 0001', 1.25], [6, 'Item 0006', 7.5], [11, 'Item 0011', 13.75], [16, 'Item 0016', 20]]);
    });

    it('reads the nested cursor a one-row read returns', function (Closure $read): void {
        $levels = nested($read($this->connection));

        $rows = $levels->all();

        expect($rows)->toBe([['N' => 1], ['N' => 2], ['N' => 3]]);
    })->with('one-row reads');

    it('stops the parent serving rows once a one-row read returns one', function (Closure $read): void {
        $parent = $this->connection->select('select ' . THREE_LEVELS . ' as levels from dual connect by level <= 2');
        $parent->first();

        $readAgain = static fn (): mixed => $read($parent);

        expect($readAgain)->toThrow(UsageException::class, 'The Cursor is closed.');
    })->with('reads of rows');

    it('fails to read them once their parent closes', function (bool $started): void {
        $parent = $this->connection->select(<<<'SQL'
            select c.id, cursor(select i.id from ref_items i where i.category_id = c.id and i.id <= 20 order by i.id) as items
              from ref_categories c
             order by c.id
            SQL);
        $child = nested($parent->all()[0]['ITEMS']);
        if ($started) {
            $child->getIterator()->current();
        }

        $parent->close();

        expect(fn (): array => $child->all())->toThrow(UsageException::class, 'The Cursor this one is nested in is closed, which closed this one too.');
    })->with(['started' => [true], 'unread' => [false]]);

    it('fails to read one from a one-row read once its parent closes', function (): void {
        $parent = $this->connection->select('select ' . THREE_LEVELS . ' as levels from dual');
        $levels = nested($parent->first()['LEVELS'] ?? null);

        $parent->close();

        expect(fn (): array => $levels->all())->toThrow(UsageException::class, 'The Cursor this one is nested in is closed, which closed this one too.');
    });

    it('frees the parent server cursor once the row and its nested cursor are destroyed', function (): void {
        $connection = $this->connect(statementCacheSize: 0);
        $row = $connection->select('select 1 as first_keeps, ' . THREE_LEVELS . ' as levels from dual')->first();
        nested($row['LEVELS'] ?? null)->all();
        $openWhileHeld = $this->openCursors($connection, 'first_keeps');

        unset($row);

        expect($openWhileHeld)->toBe(1)
            ->and($this->openCursors($connection, 'first_keeps'))->toBe(0);
    });

    it('frees the server cursor at once when a one-row read returns none', function (string $sql, Closure $read): void {
        $connection = $this->connect(statementCacheSize: 0);
        $cursor = $connection->select($sql);

        $read($cursor);

        expect($this->openCursors($connection, 'frees_at_once'))->toBe(0);
    })->with('one-row reads that return no nested cursor');

    it('keeps one from a one-row read readable when the same query runs again', function (): void {
        $sql = 'select 1 as id, ' . THREE_LEVELS . ' as levels from dual';
        $levels = nested($this->connection->select($sql)->first()['LEVELS'] ?? null);

        $this->connection->select($sql)->first();

        expect($levels->all())->toBe([['N' => 1], ['N' => 2], ['N' => 3]]);
    });

    it('fetches them with the fetch size of the execution', function (): void {
        $sid = $this->sid($this->connection);
        $options = new Options(fetchSize: 3, values: new ValueMapping(numbers: NumberMode::Float), keyCase: KeyCase::Lower);
        $parent = $this->connection->select('select cursor(select level / 2 as half from dual connect by level <= 7) as halves from dual', options: $options);
        $halves = nested($parent->all()[0]['halves']);
        $rows = [];

        $trips = roundTrips($sid, static function () use ($halves, &$rows): void {
            $rows = $halves->all();
        });

        expect($rows)->toBe([['half' => 0.5], ['half' => 1], ['half' => 1.5], ['half' => 2], ['half' => 2.5], ['half' => 3], ['half' => 3.5]])
            ->and($trips)->toBe(3);
    });
});

const THREE_LEVELS = 'cursor(select level as n from dual connect by level <= 3)';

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

function nested(mixed $cell): Cursor
{
    assert($cell instanceof Cursor);

    return $cell;
}
