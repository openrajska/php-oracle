<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Tests\Functional\Statement\CursorTest;

use Fiber;
use Rajska\Oracle\Database\Binds\Out;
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

beforeEach(function (): void {
    schema()->run('create table cursor_items (id number(10) primary key, name varchar2(100) not null, price number(10, 2) not null)');
    schema()->run(<<<'SQL'
        insert into cursor_items (id, name, price)
        select level, 'Item ' || lpad(level, 4, '0'), level * 1.25 from dual connect by level <= 30
        SQL);
    schema()->run('create table cursor_writes (id number)');
});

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
        $cursor = connect()->select('select level n from dual connect by level <= 5', [], new Options(fetchSize: 2));
        $cursor->getIterator()->current();

        $rows = iterator_to_array($cursor);

        expect($rows)->toBe([1 => ['N' => 2], 2 => ['N' => 3], 3 => ['N' => 4], 4 => ['N' => 5]]);
    });

    it('should be able to read the remaining rows', function (): void {
        $cursor = connect()->select('select level n from dual connect by level <= 5', [], new Options(fetchSize: 2));
        $cursor->getIterator()->current();

        $rows = $cursor->all();

        expect($rows)->toBe([['N' => 2], ['N' => 3], ['N' => 4], ['N' => 5]]);
    });

    it('gives a foreach no rows once every row was read', function (): void {
        $cursor = connect()->select('select level n from dual connect by level <= 5');
        $cursor->all();

        $rows = iterator_to_array($cursor);

        expect($rows)->toBeEmpty();
    });

    it('gives no remaining rows once every row was read', function (): void {
        $cursor = connect()->select('select level n from dual connect by level <= 5');
        iterator_to_array($cursor);

        $rows = $cursor->all();

        expect($rows)->toBeEmpty();
    });
});

describe('reading the next row', function (): void {
    it('should be able to read the next row', function (): void {
        $cursor = connect()->select('select level n from dual connect by level <= 5');
        $cursor->getIterator()->current();

        $row = $cursor->first();

        expect($row)->toBe(['N' => 2]);
    });

    it('should be able to read the first column of the next row', function (): void {
        $cursor = connect()->select('select level n from dual connect by level <= 5');
        $cursor->getIterator()->current();

        $value = $cursor->value();

        expect($value)->toBe(2);
    });

    it('should be able to read the first column under either row shape', function (RowShape $rowShape): void {
        $cursor = connect()->select('select level n from dual connect by level <= 5', [], new Options(rowShape: $rowShape));

        $value = $cursor->value();

        expect($value)->toBe(1);
    })->with([RowShape::Assoc, RowShape::List]);

    it('closes the cursor once it reads the next row', function (string $read): void {
        $cursor = connect()->select('select level n from dual connect by level <= 5');

        $cursor->$read();

        expect(fn (): array => $cursor->all())->toThrow(UsageException::class, 'The Cursor is closed.');
    })->with(['first', 'value']);

    it('gives null when there is no next row', function (string $read): void {
        $cursor = connect()->select('select 1 from dual where 1 = 0');

        $value = $cursor->$read();

        expect($value)->toBeNull();
    })->with(['first', 'value']);
});

describe('closing', function (): void {
    it('should not be able to read a closed cursor', function (string $read): void {
        $cursor = connect()->select('select level n from dual connect by level <= 5', [], new Options(fetchSize: 2));
        $cursor->getIterator()->current();

        $cursor->close();

        expect(fn (): mixed => $cursor->$read())->toThrow(UsageException::class, 'The Cursor is closed.');
    })->with(['all', 'first', 'value']);

    it('should not be able to iterate a closed cursor', function (): void {
        $cursor = connect()->select('select level n from dual connect by level <= 5', [], new Options(fetchSize: 2));
        $cursor->getIterator()->current();

        $cursor->close();

        expect(fn (): array => iterator_to_array($cursor))->toThrow(UsageException::class, 'The Cursor is closed.');
    });

    it('should be able to close a cursor twice', function (): void {
        $cursor = connect()->select('select level n from dual connect by level <= 5');
        $cursor->close();

        expect(fn () => $cursor->close())->not->toThrow(Throwable::class);
    });

    it('frees the server cursor of a cursor dropped half read', function (): void {
        $connection = connect(statementCacheSize: 0);
        $cursor = $connection->select('select level as dropped_half_read from dual connect by level <= 5', [], new Options(fetchSize: 2));
        $cursor->getIterator()->current();

        unset($cursor);

        expect($this->openCursors($connection, 'dropped_half_read'))->toBe(0);
    });
});

describe('closing the connection', function (): void {
    it('should not be able to read a cursor with rows left in its batch', function (): void {
        $connection = connect();
        $cursor = $connection->select('select level n from dual connect by level <= 5');
        $cursor->getIterator()->current();

        $connection->close();

        expect(fn (): array => $cursor->all())->toThrow(UsageException::class, 'The Connection is closed.');
    });

    it('should not be able to read a ref cursor', function (): void {
        $connection = connect();
        $cursor = $connection->run('begin open :c for select 1 from dual; end;', ['c' => new Out\RefCursor()])->out('c')->cursor();

        $connection->close();

        expect(fn (): array => $cursor->all())->toThrow(UsageException::class, 'The Connection is closed.');
    });

    it('should not be able to read a nested cursor', function (): void {
        $connection = connect();
        $nested = $connection->select('select cursor(select 1 from dual) from dual')->value();

        $connection->close();

        assert($nested instanceof Cursor);
        expect(fn (): array => $nested->all())->toThrow(UsageException::class, 'The Connection is closed.');
    });

    it('should not be able to read an implicit result', function (): void {
        $connection = connect();
        [$result] = $connection->run('declare c sys_refcursor; begin open c for select 1 from dual; dbms_sql.return_result(c); end;')->results();

        $connection->close();

        expect(fn (): array => $result->all())->toThrow(UsageException::class, 'The Connection is closed.');
    });

    it('should not be able to read a lob', function (): void {
        $connection = connect();
        $lob = $connection->select("select to_clob('text') from dual")->value();

        $connection->close();

        assert($lob instanceof Lob);
        expect(fn (): string => $lob->contents())->toThrow(UsageException::class, 'The Connection is closed.');
    });

    it('should not be able to read the rest of a lob stream', function (): void {
        $connection = connect();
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

        $connection->close();

        expect(fn (): false | string => stream_get_contents($stream))->toThrow(UsageException::class, 'The Connection is closed.');
    });
});

describe('cursors side by side', function (): void {
    it('should be able to read two cursors interleaved with a commit between batches', function (): void {
        $connection = connect();
        $ids = $connection->select('select id from cursor_items where id <= 4 order by id', [], new Options(fetchSize: 2));
        $names = $connection->select('select name from cursor_items where id <= 4 order by id', [], new Options(fetchSize: 2));
        $ids->getIterator()->current();
        $names->getIterator()->current();
        $connection->run('update cursor_items set name = name where id = 1');

        $otherIds = $ids->all();
        $otherNames = $names->all();

        expect($otherIds)->toBe([['ID' => 2], ['ID' => 3], ['ID' => 4]])
            ->and($otherNames)->toBe([['NAME' => 'Item 0002'], ['NAME' => 'Item 0003'], ['NAME' => 'Item 0004']]);
    });

    it('should be able to read cursors from two fibers alternately', function (): void {
        $connection = connect();
        $ids = $connection->select('select id from cursor_items where id <= 4 order by id', [], new Options(fetchSize: 2));
        $names = $connection->select('select name from cursor_items where id <= 4 order by id', [], new Options(fetchSize: 2));
        $readOneRowThenTheRest = static function (Cursor $cursor): void {
            Fiber::suspend($cursor->getIterator()->current());
            Fiber::suspend($cursor->all());
        };
        $idFiber = new Fiber($readOneRowThenTheRest);
        $nameFiber = new Fiber($readOneRowThenTheRest);

        $firstId = $idFiber->start($ids);
        $firstName = $nameFiber->start($names);
        $otherIds = $idFiber->resume();
        $otherNames = $nameFiber->resume();

        expect($firstId)->toBe(['ID' => 1])
            ->and($firstName)->toBe(['NAME' => 'Item 0001'])
            ->and($otherIds)->toBe([['ID' => 2], ['ID' => 3], ['ID' => 4]])
            ->and($otherNames)->toBe([['NAME' => 'Item 0002'], ['NAME' => 'Item 0003'], ['NAME' => 'Item 0004']]);
    });
});

describe('options', function (): void {
    it('should be able to read rows with the key case of the config', function (): void {
        $connection = connect(keyCase: KeyCase::Lower);

        $row = $connection->select('select id, name from cursor_items where id = 1')->first();

        expect($row)->toBe(['id' => 1, 'name' => 'Item 0001']);
    });

    it('should be able to read numbers with the value mapping of the config', function (): void {
        $connection = connect(values: new ValueMapping(numbers: NumberMode::Float));

        $row = $connection->select('select 12.5 half, 5 five from dual')->first();

        expect($row)->toBe(['HALF' => 12.5, 'FIVE' => 5]);
    });

    it('should be able to override the row shape for one execution', function (): void {
        $connection = connect(keyCase: KeyCase::Lower);
        $options = new Options(rowShape: RowShape::List);

        $row = $connection->select('select id, name from cursor_items where id = 1', [], $options)->first();

        expect($row)->toBe([1, 'Item 0001']);
    });

    it('should be able to override the key case for one execution', function (): void {
        $connection = connect(keyCase: KeyCase::Lower);
        $options = new Options(keyCase: KeyCase::Native);

        $row = $connection->select('select id, name from cursor_items where id = 1', [], $options)->first();

        expect($row)->toBe(['ID' => 1, 'NAME' => 'Item 0001']);
    });

    it('should be able to override the value mapping for one execution', function (): void {
        $connection = connect(values: new ValueMapping(numbers: NumberMode::Float));
        $options = new Options(values: new ValueMapping());

        $row = $connection->select('select 12.5 half, 5 five from dual', [], $options)->first();

        expect($row)->toBe(['HALF' => '12.5', 'FIVE' => 5]);
    });

    it('keeps the config for the next execution after an override', function (): void {
        $connection = connect(keyCase: KeyCase::Lower);
        $connection->select('select id, name from cursor_items where id = 1', [], new Options(keyCase: KeyCase::Native))->first();

        $row = $connection->select('select id, name from cursor_items where id = 1')->first();

        expect($row)->toBe(['id' => 1, 'name' => 'Item 0001']);
    });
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
