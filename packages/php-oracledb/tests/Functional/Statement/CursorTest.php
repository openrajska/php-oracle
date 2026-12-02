<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Tests\Functional\Statement\CursorTest;

use Closure;
use Fiber;
use Rajska\Oracle\Database\Binds\Out;
use Rajska\Oracle\Database\Connection;
use Rajska\Oracle\Database\DataType\Type;
use Rajska\Oracle\Database\DataType\VectorFormat;
use Rajska\Oracle\Database\Exceptions\UsageException;
use Rajska\Oracle\Database\Lob\Lob;
use Rajska\Oracle\Database\Statement\Column;
use Rajska\Oracle\Database\Statement\Cursor;
use Rajska\Oracle\Database\Statement\KeyCase;
use Rajska\Oracle\Database\Statement\NumberMode;
use Rajska\Oracle\Database\Statement\Options;
use Rajska\Oracle\Database\Statement\RowShape;
use Rajska\Oracle\Database\Statement\ValueMapping;
use Rajska\Oracle\Database\Tests\Functional\TestCase;
use Throwable;

uses(TestCase::class);

const FIVE_ROWS = 'select level n from dual connect by level <= 5';

beforeEach(function (): void {
    schema()->run('create table cursor_items (id number(10) primary key, name varchar2(100) not null, price number(10, 2) not null)');
    schema()->run(<<<'SQL'
        insert into cursor_items (id, name, price)
        select level, 'Item ' || lpad(level, 4, '0'), level * 1.25 from dual connect by level <= 30
        SQL);
    schema()->run('create table cursor_writes (id number)');
});

dataset('reads of the next row', [
    'as a row' => ['first', ['N' => 2]],
    'as a value' => ['value', 2],
]);

/**
 * Config fields, the execute Options that override them, a query, and its
 * row under each.
 */
dataset('options that override the config', [
    'the row shape' => [
        ['keyCase' => KeyCase::Lower],
        new Options(rowShape: RowShape::List),
        'select id, name from cursor_items where id = 1',
        ['id' => 1, 'name' => 'Item 0001'],
        [1, 'Item 0001'],
    ],
    'the key case' => [
        ['keyCase' => KeyCase::Lower],
        new Options(keyCase: KeyCase::Native),
        'select id, name from cursor_items where id = 1',
        ['id' => 1, 'name' => 'Item 0001'],
        ['ID' => 1, 'NAME' => 'Item 0001'],
    ],
    'the value mapping' => [
        ['values' => new ValueMapping(numbers: NumberMode::Float)],
        new Options(values: new ValueMapping()),
        'select 12.5 half, 5 five from dual',
        ['HALF' => 12.5, 'FIVE' => 5],
        ['HALF' => '12.5', 'FIVE' => 5],
    ],
]);

describe('queries', function (): void {
    it('should be able to select the rows of a query', function (): void {
        $selected = connect()->select('select id, name from cursor_items where id <= :last order by id', ['last' => 3])->all();

        expect($selected)->toBe([['ID' => 1, 'NAME' => 'Item 0001'], ['ID' => 2, 'NAME' => 'Item 0002'], ['ID' => 3, 'NAME' => 'Item 0003']]);
    });

    it('gives the same cursor every time the rows are read', function (): void {
        $execution = connect()->run('select 1 as one from dual');

        $rows = $execution->rows();

        expect($execution->rows())->toBe($rows);
    });

    it('should not be able to run a statement that is not a query through select', function (): void {
        $connection = connect();

        expect(fn (): Cursor => $connection->select('insert into cursor_writes values (1)'))->toThrow(function (UsageException $usageException): void {
            expect($usageException->getMessage())->toBe('select() runs a query, and this statement is not one; run it with run().')
                ->and($usageException->sql())->toBe('insert into cursor_writes values (1)');
        })
            ->and($connection->select('select count(*) from cursor_writes')->value())->toBe(0);
    });

    it('should be able to describe its columns before the first row', function (): void {
        $cursor = connect()->select(
            "select id, price, to_vector('[1,2,3]', 3, float32) embedding from cursor_items where id = 1",
            [],
            new Options(keyCase: KeyCase::Lower),
        );

        $columns = $cursor->columns();

        expect($columns)->toEqual([
            new Column(name: 'id', type: Type::Number, nullable: false, precision: 10, scale: 0, maxSize: null, objectType: null, vectorDimensions: null, vectorFormat: null, sparse: false),
            new Column(name: 'price', type: Type::Number, nullable: false, precision: 10, scale: 2, maxSize: null, objectType: null, vectorDimensions: null, vectorFormat: null, sparse: false),
            new Column(name: 'embedding', type: Type::Vector, nullable: true, precision: null, scale: null, maxSize: null, objectType: null, vectorDimensions: 3, vectorFormat: VectorFormat::Float32, sparse: false),
        ]);
    });
});

describe('reading rows', function (): void {
    it('should be able to continue reading where it stopped', function (): void {
        $cursor = connect()->select(FIVE_ROWS, [], new Options(fetchSize: 2));
        $seen = [];
        foreach ($cursor as $position => $row) {
            $seen[$position] = $row['N'];
            if ($position === 2) {
                break;
            }
        }

        foreach ($cursor as $position => $row) {
            $seen[$position] = $row['N'];
        }

        expect($seen)->toBe([0 => 1, 1 => 2, 2 => 3, 3 => 4, 4 => 5]);
    });

    it('should not be able to read the rows again once every row was read', function (Closure $read): void {
        $cursor = connect()->select(FIVE_ROWS, [], new Options(fetchSize: 2));
        iterator_to_array($cursor);

        $rows = $read($cursor);

        expect($rows)->toBeEmpty();
    })->with([
        'a foreach' => [iterator_to_array(...)],
        'all the rows' => [static fn (Cursor $cursor): array => $cursor->all()],
    ]);

    it('should be able to read the remaining rows', function (): void {
        $cursor = connect()->select(FIVE_ROWS, [], new Options(fetchSize: 2));
        foreach ($cursor as $row) {
            break;
        }

        $rows = $cursor->all();

        expect($rows)->toBe([['N' => 2], ['N' => 3], ['N' => 4], ['N' => 5]]);
    });

    it('should be able to read the next row', function (string $read, mixed $expected): void {
        $cursor = connect()->select(FIVE_ROWS);
        foreach ($cursor as $row) {
            break;
        }

        $value = $cursor->$read();

        expect($value)->toBe($expected);
    })->with('reads of the next row');

    it('closes the cursor once it reads the next row', function (string $read): void {
        $cursor = connect()->select(FIVE_ROWS);
        foreach ($cursor as $row) {
            break;
        }

        $cursor->$read();

        expect(fn (): array => $cursor->all())->toThrow(UsageException::class, 'The Cursor is closed.');
    })->with('reads of the next row');

    it('gives null for the next row of an empty result', function (string $read): void {
        $cursor = connect()->select('select 1 from dual where 1 = 0');

        $value = $cursor->$read();

        expect($value)->toBeNull();
    })->with('reads of the next row');

    it('should be able to read the first column under either row shape', function (RowShape $rowShape): void {
        $cursor = connect()->select(FIVE_ROWS, [], new Options(rowShape: $rowShape));

        $value = $cursor->value();

        expect($value)->toBe(1);
    })->with(['rows keyed by column' => [RowShape::Assoc], 'rows as lists' => [RowShape::List]]);
});

describe('closing', function (): void {
    it('should not be able to read a closed cursor', function (Closure $read): void {
        $cursor = connect()->select(FIVE_ROWS, [], new Options(fetchSize: 2));
        foreach ($cursor as $row) {
            break;
        }

        $cursor->close();

        expect(fn () => $read($cursor))->toThrow(UsageException::class, 'The Cursor is closed.');
    })->with([
        'a foreach' => [iterator_to_array(...)],
        'all the rows' => [static fn (Cursor $cursor): array => $cursor->all()],
        'the first row' => [static fn (Cursor $cursor): array | null => $cursor->first()],
        'the first value' => [static fn (Cursor $cursor): mixed => $cursor->value()],
    ]);

    it('should be able to close a cursor twice', function (): void {
        $cursor = connect()->select(FIVE_ROWS, [], new Options(fetchSize: 2));
        $cursor->close();

        expect(fn () => $cursor->close())->not->toThrow(Throwable::class);
    });

    it('should not be able to read results after their connection closes', function (Closure $open): void {
        $connection = connect();
        $read = $open($connection);

        $connection->close();

        expect($read)->toThrow(UsageException::class, 'The Connection is closed.');
    })->with([
        'a cursor with rows left in its batch' => [static function (Connection $connection): Closure {
            $cursor = $connection->select(FIVE_ROWS);
            foreach ($cursor as $row) {
                break;
            }

            return $cursor->all(...);
        }],
        'a ref cursor' => [static fn (Connection $connection): Closure => $connection->run('begin open :c for select 1 from dual; end;', ['c' => new Out\RefCursor()])->out('c')->cursor()->all(...)],
        'a nested cursor' => [static function (Connection $connection): Closure {
            $cursor = $connection->select('select cursor(select 1 from dual) n from dual')->all()[0]['N'];
            assert($cursor instanceof Cursor);

            return $cursor->all(...);
        }],
        'an implicit result' => [static fn (Connection $connection): Closure => $connection->run('declare c sys_refcursor; begin open c for select 1 from dual; dbms_sql.return_result(c); end;')->results()[0]->all(...)],
        'a lob' => [static function (Connection $connection): Closure {
            $lob = $connection->select("select to_clob('text') from dual")->value();
            assert($lob instanceof Lob);

            return $lob->contents(...);
        }],
        'a lob stream read part way' => [static function (Connection $connection): Closure {
            $lob = $connection->run(<<<'SQL'
                declare
                    l blob;
                begin
                    dbms_lob.createtemporary(l, true);
                    for i in 1 .. 64 loop
                        dbms_lob.writeappend(l, 32767, utl_raw.copies(hextoraw('00'), 32767));
                    end loop;
                    :l := l;
                end;
                SQL, ['l' => new Out\Blob()])->out('l')->lob();
            assert($lob instanceof Lob);
            $stream = $lob->stream();
            fread($stream, 8192);

            return static fn (): false | string => stream_get_contents($stream);
        }],
    ]);

    it('frees the server cursors of cursors dropped half read', function (): void {
        $connection = connect();
        $options = new Options(fetchSize: 2);

        for ($i = 0; $i < 2000; ++$i) {
            $cursor = $connection->select(FIVE_ROWS, [], $options);
            foreach ($cursor as $row) {
                break;
            }
            unset($cursor);
        }

        expect($connection->select('select count(*) from (' . FIVE_ROWS . ')')->value())->toBe(5);
    });
});

describe('cursors side by side', function (): void {
    it('should be able to read two cursors interleaved with writes and commits between batches', function (): void {
        $connection = connect();
        $options = new Options(fetchSize: 3);
        $sql = 'select id from cursor_items where id <= :last order by id';
        $iterators = [
            $connection->select($sql, ['last' => 10], $options)->getIterator(),
            $connection->select($sql, ['last' => 10], $options)->getIterator(),
        ];
        $ids = [[], []];

        while ($iterators[0]->valid() || $iterators[1]->valid()) {
            foreach ($iterators as $which => $rows) {
                if ($rows->valid()) {
                    $ids[$which][] = $rows->current()['ID'];
                    $rows->next();
                }
            }
            $connection->run('update cursor_items set name = name where id = 1');
            $connection->run('commit');
        }

        expect($ids)->toBe([range(1, 10), range(1, 10)]);
    });

    it('should be able to read cursors from two fibers interleaved', function (): void {
        $connection = connect();
        $sql = 'select id from cursor_items where id <= 10 order by id';
        $read = [];
        $fibers = [];
        foreach (['a', 'b'] as $name) {
            $cursor = $connection->select($sql, [], new Options(fetchSize: 3));
            $fibers[$name] = new Fiber(static function () use ($cursor, $name, &$read): void {
                foreach ($cursor as $row) {
                    $read[$name][] = $row['ID'];
                    Fiber::suspend();
                }
            });
        }

        foreach ($fibers as $fiber) {
            $fiber->start();
        }
        while (array_filter($fibers, static fn (Fiber $fiber): bool => ! $fiber->isTerminated()) !== []) {
            foreach ($fibers as $fiber) {
                if (! $fiber->isTerminated()) {
                    $fiber->resume();
                }
            }
        }

        expect($read)->toBe(['a' => range(1, 10), 'b' => range(1, 10)]);
    });
});

describe('options', function (): void {
    it('should be able to read rows as the config says', function (array $fields, Options $options, string $sql, mixed $configured): void {
        $connection = connect(...$fields);

        $row = $connection->select($sql)->first();

        expect($row)->toBe($configured);
    })->with('options that override the config');

    it('should be able to override the config for one execution', function (array $fields, Options $options, string $sql, mixed $configured, mixed $overridden): void {
        $connection = connect(...$fields);

        $row = $connection->select($sql, [], $options)->first();

        expect($row)->toBe($overridden);
    })->with('options that override the config');

    it('keeps the config for the next execution after an override', function (array $fields, Options $options, string $sql, mixed $configured): void {
        $connection = connect(...$fields);
        $connection->select($sql, [], $options)->first();

        $row = $connection->select($sql)->first();

        expect($row)->toBe($configured);
    })->with('options that override the config');
});

describe('compilation warnings', function (): void {
    it('should be able to report a compilation error as a warning', function (): void {
        $execution = connect()->run('create or replace procedure cursor_warned is begin no_such_thing; end;');

        $warning = $execution->warning();

        expect($warning)->not->toBeNull()
            ->and($execution->affected())->toBe(0);
    });

    it('gives no warning for a unit that compiles', function (): void {
        $execution = connect()->run('create or replace procedure cursor_compiled is begin null; end;');

        $warning = $execution->warning();

        expect($warning)->toBeNull();
    });
});
