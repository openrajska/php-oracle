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

uses(TestCase::class);

beforeEach(function (): void {
    schema()->run('create table cursor_items (id number(10) primary key, name varchar2(100) not null, price number(10, 2) not null)');
    schema()->run(<<<'SQL'
        insert into cursor_items (id, name, price)
        select level, 'Item ' || lpad(level, 4, '0'), level * 1.25 from dual connect by level <= 30
        SQL);
    schema()->run('create table cursor_writes (id number)');

    $this->connection = $this->connect();
});

/**
 * @return iterable<string, array{Closure(Cursor): mixed, mixed}>
 */
dataset('nextRowReads', function () {
    yield 'first()' => [static fn (Cursor $cursor): mixed => $cursor->first(), ['N' => 2]];
    yield 'value()' => [static fn (Cursor $cursor): mixed => $cursor->value(), 2];
});

/**
 * Config fields, the execute Options that override them, a query, and its
 * row under each.
 *
 * @return iterable<string, array{array<string, mixed>, Options, string, mixed, mixed}>
 */
dataset('configOverrides', function () {
    $item = 'select id, name from cursor_items where id = 1';
    $numbers = 'select 12.5 half, 5 five from dual';
    yield 'row shape' => [
        ['keyCase' => KeyCase::Lower],
        new Options(rowShape: RowShape::List),
        $item,
        ['id' => 1, 'name' => 'Item 0001'],
        [1, 'Item 0001'],
    ];
    yield 'key case' => [
        ['keyCase' => KeyCase::Lower],
        new Options(keyCase: KeyCase::Native),
        $item,
        ['id' => 1, 'name' => 'Item 0001'],
        ['ID' => 1, 'NAME' => 'Item 0001'],
    ];
    yield 'value mapping' => [
        ['values' => new ValueMapping(numbers: NumberMode::Float)],
        new Options(values: new ValueMapping()),
        $numbers,
        ['HALF' => 12.5, 'FIVE' => 5],
        ['HALF' => '12.5', 'FIVE' => 5],
    ];
});

/**
 * Each result a Connection hands out, opened, and a read of it.
 *
 * @return iterable<string, array{Closure(Connection): (Closure(): mixed)}>
 */
dataset('connectionResults', function () {
    yield 'a Cursor with rows left in its batch' => [static function (Connection $connection): Closure {
        $cursor = $connection->select(FIVE_ROWS);
        foreach ($cursor as $row) {
            break;
        }

        return $cursor->all(...);
    }];
    yield 'a REF CURSOR' => [static function (Connection $connection): Closure {
        $cursor = $connection->run('begin open :c for select 1 from dual; end;', ['c' => new Out\RefCursor()])->out('c')->cursor();

        return $cursor->all(...);
    }];
    yield 'a nested Cursor' => [static function (Connection $connection): Closure {
        $cursor = $connection->select('select cursor(select 1 from dual) n from dual')->all()[0]['N'];
        assert($cursor instanceof Cursor);

        return $cursor->all(...);
    }];
    yield 'an Implicit result' => [static function (Connection $connection): Closure {
        [$cursor] = $connection->run('declare c sys_refcursor; begin open c for select 1 from dual; dbms_sql.return_result(c); end;')->results();

        return $cursor->all(...);
    }];
    yield 'a Lob' => [static function (Connection $connection): Closure {
        $lob = $connection->select("select to_clob('text') from dual")->value();
        assert($lob instanceof Lob);

        return $lob->contents(...);
    }];
    yield 'a Lob stream read part way' => [static function (Connection $connection): Closure {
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
    }];
});

describe('queries', function (): void {
    it('gives the same rows as running the query', function (): void {
        $sql = 'select id, name from cursor_items where id <= :last order by id';

        $selected = $this->connection->select($sql, ['last' => 3])->all();

        expect($selected)->toBe($this->connection->run($sql, ['last' => 3])->rows()->all())
            ->and($selected)->toHaveCount(3);
    });

    it('gives the same cursor every time the rows are read', function (): void {
        $execution = $this->connection->run('select 1 as one from dual');

        $rows = $execution->rows();

        expect($execution->rows())->toBe($rows);
    });

    it('refuses a statement that is not a query without running it', function (): void {
        $select = fn () => $this->connection->select('insert into cursor_writes values (1)');

        expect($select)->toThrow(function (UsageException $usageException): void {
            expect($usageException->getMessage())->toBe('select() runs a query, and this statement is not one; run it with run().')
                ->and($usageException->sql())->toBe('insert into cursor_writes values (1)');
        })
            ->and($this->connection->select('select count(*) from cursor_writes')->value())->toBe(0);
    });

    it('describes its columns before the first row', function (): void {
        $cursor = $this->connection->select(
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

describe('round trips', function (): void {
    it('executes and brings the first batch in one round trip', function (): void {
        $sid = $this->sid($this->connection);

        $trips = roundTrips($sid, fn (): Cursor => $this->connection->select('select id from cursor_items order by id', [], new Options(fetchSize: 10)));

        expect($trips)->toBe(1);
    });

    it('fetches each further batch in one round trip', function (): void {
        $sid = $this->sid($this->connection);
        $cursor = $this->connection->select('select id from cursor_items order by id', [], new Options(fetchSize: 10));

        $trips = roundTrips($sid, static fn (): array => $cursor->all());

        expect($trips)->toBe(2);
    });
});

describe('reading rows', function (): void {
    it('reads once and continues where it stopped', function (): void {
        $cursor = $this->connection->select(FIVE_ROWS, [], new Options(fetchSize: 2));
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

        expect($seen)->toBe([0 => 1, 1 => 2, 2 => 3, 3 => 4, 4 => 5])
            ->and(iterator_to_array($cursor))->toBeEmpty();
    });

    it('returns the remaining rows', function (): void {
        $cursor = $this->connection->select(FIVE_ROWS, [], new Options(fetchSize: 2));
        foreach ($cursor as $row) {
            break;
        }

        $rows = $cursor->all();

        expect($rows)->toBe([['N' => 2], ['N' => 3], ['N' => 4], ['N' => 5]])
            ->and($cursor->all())->toBeEmpty();
    });

    it('reads the next row and closes the cursor', function (Closure $read, mixed $expected): void {
        $cursor = $this->connection->select(FIVE_ROWS);
        foreach ($cursor as $row) {
            break;
        }

        $value = $read($cursor);

        expect($value)->toBe($expected);
        assertClosed($cursor);
    })->with('nextRowReads');

    it('gives null for an empty result', function (Closure $read): void {
        $cursor = $this->connection->select('select 1 from dual where 1 = 0');

        $value = $read($cursor);

        expect($value)->toBeNull();
    })->with('nextRowReads');

    it('reads the first column under either row shape', function (RowShape $rowShape): void {
        $cursor = $this->connection->select(FIVE_ROWS, [], new Options(rowShape: $rowShape));

        $value = $cursor->value();

        expect($value)->toBe(1);
    })->with([RowShape::Assoc, RowShape::List]);
});

describe('closing', function (): void {
    it('fails to read after close and allows a second close', function (): void {
        $cursor = $this->connection->select(FIVE_ROWS, [], new Options(fetchSize: 2));
        foreach ($cursor as $row) {
            break;
        }

        $cursor->close();
        $cursor->close();

        assertClosed($cursor);
    });

    it('fails to read results after their connection closes', function (Closure $open): void {
        $connection = $this->connect();
        $read = $open($connection);

        $connection->close();

        expect($read)->toThrow(UsageException::class, 'The Connection is closed.');
    })->with('connectionResults');

    it('frees the server cursors of cursors dropped half read', function (): void {
        $options = new Options(fetchSize: 2);

        for ($i = 0; $i < 2000; ++$i) {
            $cursor = $this->connection->select(FIVE_ROWS, [], $options);
            foreach ($cursor as $row) {
                break;
            }
            unset($cursor);
        }

        expect($this->connection->select('select count(*) from (' . FIVE_ROWS . ')')->value())->toBe(5);
    });
});

describe('cursors side by side', function (): void {
    it('reads two cursors interleaved with writes and commits between batches', function (): void {
        $options = new Options(fetchSize: 3);
        $sql = 'select id from cursor_items where id <= :last order by id';
        $iterators = [
            $this->connection->select($sql, ['last' => 10], $options)->getIterator(),
            $this->connection->select($sql, ['last' => 10], $options)->getIterator(),
        ];
        $ids = [[], []];

        while ($iterators[0]->valid() || $iterators[1]->valid()) {
            foreach ($iterators as $which => $rows) {
                if ($rows->valid()) {
                    $ids[$which][] = $rows->current()['ID'];
                    $rows->next();
                }
            }
            $this->connection->run('update cursor_items set name = name where id = 1');
            $this->connection->run('commit');
        }

        expect($ids)->toBe([range(1, 10), range(1, 10)]);
    });

    it('reads cursors from two fibers interleaved', function (): void {
        $sql = 'select id from cursor_items where id <= 10 order by id';
        $read = [];
        $fibers = [];
        foreach (['a', 'b'] as $name) {
            $cursor = $this->connection->select($sql, [], new Options(fetchSize: 3));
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
    it('reads rows as the config says', function (array $fields, Options $options, string $sql, mixed $configured): void {
        $connection = $this->connect(...$fields);

        $row = $connection->select($sql)->first();

        expect($row)->toBe($configured);
    })->with('configOverrides');

    it('lets execute options override the config for that execution only', function (array $fields, Options $options, string $sql, mixed $configured, mixed $overridden): void {
        $connection = $this->connect(...$fields);

        $row = $connection->select($sql, [], $options)->first();

        expect($row)->toBe($overridden)
            ->and($connection->select($sql)->first())->toBe($configured);
    })->with('configOverrides');
});

describe('compilation warnings', function (): void {
    it('reports a compilation error as a warning', function (): void {
        $execution = $this->connection->run('create or replace procedure cursor_warned is begin no_such_thing; end;');

        $warning = $execution->warning();

        expect($warning)->not->toBeNull()
            ->and($execution->affected())->toBe(0);
    });

    it('gives no warning for a unit that compiles', function (): void {
        $execution = $this->connection->run('create or replace procedure cursor_compiled is begin null; end;');

        $warning = $execution->warning();

        expect($warning)->toBeNull();
    });
});

const FIVE_ROWS = 'select level n from dual connect by level <= 5';

/*
 * 30 items, three fetches of 10: item n is named 'Item 000n'.
 */

function assertClosed(Cursor $cursor): void
{
    foreach ([
        'foreach' => static fn (): array => iterator_to_array($cursor),
        'all()' => $cursor->all(...),
        'first()' => $cursor->first(...),
        'value()' => $cursor->value(...),
    ] as $read => $call) {
        expect($call)->toThrow(UsageException::class, message: "$read after close() succeeded.");
    }
}
