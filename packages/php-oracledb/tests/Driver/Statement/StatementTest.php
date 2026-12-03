<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Tests\Driver\Statement\StatementTest;

use Rajska\Oracle\Database\Binds\Out;
use Rajska\Oracle\Database\Contracts\Driver\ArrayDml;
use Rajska\Oracle\Database\Contracts\Driver\Cursor;
use Rajska\Oracle\Database\Contracts\Driver\Locator;
use Rajska\Oracle\Database\Contracts\Driver\Response;
use Rajska\Oracle\Database\Exceptions\QueryException;
use Rajska\Oracle\Database\Exceptions\UniqueViolationException;
use Rajska\Oracle\Database\Exceptions\UnsupportedException;
use Rajska\Oracle\Database\Exceptions\UsageException;
use Rajska\Oracle\Database\Statement\KeyCase;
use Rajska\Oracle\Database\Statement\RowShape;
use Rajska\Oracle\Database\Tests\Driver\TestCase;
use Rajska\Oracle\Database\Tracing;

uses(TestCase::class);

beforeEach(function (): void {
    schema()->run(<<<'SQL'
        create table statement_items (
            id number(10) primary key,
            price number(10, 2) not null,
            name varchar2(100) not null,
            created_at date not null
        )
        SQL);
    schema()->run('create table statement_rows (id number(10))');
    schema()->run('create table statement_codes (id number(10) primary key, code varchar2(10) not null unique, note varchar2(100))');
    schema()->run("insert into statement_codes (id, code) values (1, 'one')");
    schema()->run('create table statement_longs (text long)');
    schema()->run('create table statement_long_raws (bytes long raw)');
    schema()->run('create type statement_point as object (x number, y number, label varchar2(30))');
    schema()->run('create type statement_numbers as table of number');
});

describe('running statements', function (): void {
    it('keeps bind values out of the sql text', function (string $statement): void {
        $tag = 'sql-text-' . bin2hex(random_bytes(6));
        $value = 'bound-value-' . bin2hex(random_bytes(6));
        $sql = \sprintf($statement, $tag);

        session()->execute($sql, ['v' => $value], $this->options());

        expect(otherSession()->select('select sql_text from v$sql where instr(sql_text, :tag) > 0', ['tag' => $tag])->value())->toBe($sql)
            ->and(otherSession()->select('select count(*) from v$sql where instr(sql_text, :value) > 0', ['value' => $value])->value())->toBe(0);
    })->with([
        'select :v /* %s */ from dual',
        'update statement_items set name = name where name = :v /* %s */',
        'declare x varchar2(100) := :v; /* %s */ begin null; end;',
    ]);

    it('should be able to run every kind of statement', function (string $sql, int $rowCount, bool $query): void {
        $execution = session()->execute($sql, [], $this->options());

        expect($execution->rowCount())->toBe($rowCount)
            ->and($execution->cursor() instanceof Cursor)->toBe($query)
            ->and($execution->outValues())->toBeEmpty()
            ->and($execution->implicitResults())->toBeEmpty()
            ->and($execution->warning())->toBeNull();
    })->with([
        'a ddl statement' => ['create or replace view statement_view as select 1 as x from dual', 0, false],
        'a dml statement' => ['insert into statement_rows select level from dual connect by level <= 3', 3, false],
        'a query' => ['select id from statement_rows', 0, true],
        'an anonymous block' => ['begin update statement_rows set id = id + 1; end;', 0, false],
    ]);

    it('should not be able to query with a statement that is not a query', function (string $sql): void {
        expect(fn (): Response => session()->query($sql, [], $this->options()))
            ->toThrow(UsageException::class, 'select() runs a query, and this statement is not one; run it with run().')
            ->and('statement_rows')->toHaveRowCount(0);
    })->with([
        'drop table statement_rows',
        'insert into statement_rows (id) values (1)',
        'begin insert into statement_rows (id) values (1); end;',
    ]);

    it('should not be able to run a statement with a fetch size out of range', function (int $fetchSize): void {
        expect(fn (): Response => session()->execute('insert into statement_rows (id) values (1)', [], $this->options(fetchSize: $fetchSize)))
            ->toThrow(UsageException::class, "'fetchSize' in \$options must be between 1 and 100000.")
            ->and('statement_rows')->toHaveRowCount(0);
    })->with([0, 100_001, 5_000_000_000]);
});

describe('rows', function (): void {
    beforeEach(function (): void {
        schema()->run('create json collection table statement_docs');
        schema()->run('insert into statement_docs values (\'{"name": "first"}\')');
    });

    it('should be able to take the row shape and key case of the options', function (RowShape $rowShape, KeyCase $keyCase, array $expected): void {
        $rows = $this->rows(session(), 'select 1 as one, 2 as "Two", 3 as "three" from dual', options: $this->options(rowShape: $rowShape, keyCase: $keyCase));

        expect($rows)->toBe($expected);
    })->with([
        'native keys, as oracle reports them' => [RowShape::Assoc, KeyCase::Native, [['ONE' => 1, 'Two' => 2, 'three' => 3]]],
        'lower keys' => [RowShape::Assoc, KeyCase::Lower, [['one' => 1, 'two' => 2, 'three' => 3]]],
        'list rows, in column order' => [RowShape::List, KeyCase::Native, [[1, 2, 3]]],
    ]);

    it('should not be able to read repeated column names as assoc rows', function (string $sql, KeyCase $keyCase): void {
        expect(fn (): Response => session()->execute($sql, [], $this->options(keyCase: $keyCase)))
            ->toThrow(function (UsageException $thrown) use ($sql): void {
                expect($thrown->getMessage())->toContain('alias', 'RowShape::List')
                    ->and($thrown->sql())->toBe($sql);
            });
    })->with([
        'the same name' => ['select 1 as a, 2 as a from dual', KeyCase::Native],
        'names equal once lowercased' => ['select 1 as a, 2 as "a" from dual', KeyCase::Lower],
    ]);

    it('should be able to read repeated column names as list rows', function (): void {
        $rows = $this->rows(session(), 'select 1 as a, 2 as a from dual', options: $this->options(rowShape: RowShape::List));

        expect($rows)->toBe([[1, 2]]);
    });

    it('should not be able to read a batch with a json value holding an oson id', function (): void {
        $cursor = $this->cursor(
            session(),
            "select level n, case when level = 5 then (select data from statement_docs) else json('{}') end doc from dual connect by level <= 10",
            options: $this->options(fetchSize: 3),
        );
        $cursor->fetchBatch();

        expect(fn (): array => $cursor->fetchBatch())->toThrow(UnsupportedException::class, 'A JSON value holds an OSON id');
    });

    it('refuses every read after one that failed, repeating its error', function (): void {
        $cursor = $this->cursor(
            session(),
            "select level n, case when level = 5 then (select data from statement_docs) else json('{}') end doc from dual connect by level <= 10",
            options: $this->options(fetchSize: 3),
        );
        $cursor->fetchBatch();

        expect(fn (): array => $cursor->fetchBatch())->toThrow(UnsupportedException::class)
            ->and(fn (): array => $cursor->fetchBatch())->toThrow(UsageException::class, 'This Cursor stopped at an error and cannot be read any further: A JSON value holds an OSON id')
            ->and(fn (): array => $cursor->fetchBatch())->toThrow(UsageException::class, 'This Cursor stopped at an error and cannot be read any further: A JSON value holds an OSON id');
    });
});

describe('column descriptions', function (): void {
    it('should be able to describe every scalar field of an empty result', function (): void {
        $cursor = $this->cursor(session(), <<<'SQL'
            select i.id, i.price, i.name, i.created_at, i.rowid,
                   cast(null as number) unconstrained, cast(null as float(53)) float53,
                   cast(null as char(5)) ch, cast(null as nchar(5)) nch, cast(null as nvarchar2(10)) nv,
                   cast(null as raw(16)) r,
                   cast(null as timestamp(3)) ts, cast(null as timestamp with time zone) tstz,
                   cast(null as timestamp(9) with local time zone) tsltz,
                   cast(null as interval day(3) to second(2)) ids, cast(null as interval year(4) to month) iym,
                   cast(null as binary_float) bf, cast(null as binary_double) bd, true b,
                   cast(null as urowid) ur, empty_clob() cl, to_nclob('') ncl, empty_blob() bl
              from statement_items i
             where 1 = 0
            SQL);

        $columns = $cursor->columns();

        expect($columns)->toBe([
            ['name' => 'ID', 'type' => 'number', 'nullable' => false, 'precision' => 10, 'scale' => 0, 'maxSize' => null, 'objectType' => null, 'vectorDimensions' => null, 'vectorFormat' => null, 'sparse' => false],
            ['name' => 'PRICE', 'type' => 'number', 'nullable' => false, 'precision' => 10, 'scale' => 2, 'maxSize' => null, 'objectType' => null, 'vectorDimensions' => null, 'vectorFormat' => null, 'sparse' => false],
            ['name' => 'NAME', 'type' => 'varchar', 'nullable' => false, 'precision' => null, 'scale' => null, 'maxSize' => 100, 'objectType' => null, 'vectorDimensions' => null, 'vectorFormat' => null, 'sparse' => false],
            ['name' => 'CREATED_AT', 'type' => 'date', 'nullable' => false, 'precision' => null, 'scale' => null, 'maxSize' => null, 'objectType' => null, 'vectorDimensions' => null, 'vectorFormat' => null, 'sparse' => false],
            ['name' => 'ROWID', 'type' => 'rowid', 'nullable' => false, 'precision' => null, 'scale' => null, 'maxSize' => null, 'objectType' => null, 'vectorDimensions' => null, 'vectorFormat' => null, 'sparse' => false],
            ['name' => 'UNCONSTRAINED', 'type' => 'number', 'nullable' => true, 'precision' => null, 'scale' => null, 'maxSize' => null, 'objectType' => null, 'vectorDimensions' => null, 'vectorFormat' => null, 'sparse' => false],
            ['name' => 'FLOAT53', 'type' => 'number', 'nullable' => true, 'precision' => 53, 'scale' => null, 'maxSize' => null, 'objectType' => null, 'vectorDimensions' => null, 'vectorFormat' => null, 'sparse' => false],
            ['name' => 'CH', 'type' => 'char', 'nullable' => true, 'precision' => null, 'scale' => null, 'maxSize' => 5, 'objectType' => null, 'vectorDimensions' => null, 'vectorFormat' => null, 'sparse' => false],
            ['name' => 'NCH', 'type' => 'nChar', 'nullable' => true, 'precision' => null, 'scale' => null, 'maxSize' => 5, 'objectType' => null, 'vectorDimensions' => null, 'vectorFormat' => null, 'sparse' => false],
            ['name' => 'NV', 'type' => 'nVarchar', 'nullable' => true, 'precision' => null, 'scale' => null, 'maxSize' => 10, 'objectType' => null, 'vectorDimensions' => null, 'vectorFormat' => null, 'sparse' => false],
            ['name' => 'R', 'type' => 'raw', 'nullable' => true, 'precision' => null, 'scale' => null, 'maxSize' => 16, 'objectType' => null, 'vectorDimensions' => null, 'vectorFormat' => null, 'sparse' => false],
            ['name' => 'TS', 'type' => 'timestamp', 'nullable' => true, 'precision' => null, 'scale' => 3, 'maxSize' => null, 'objectType' => null, 'vectorDimensions' => null, 'vectorFormat' => null, 'sparse' => false],
            ['name' => 'TSTZ', 'type' => 'timestampTz', 'nullable' => true, 'precision' => null, 'scale' => 6, 'maxSize' => null, 'objectType' => null, 'vectorDimensions' => null, 'vectorFormat' => null, 'sparse' => false],
            ['name' => 'TSLTZ', 'type' => 'timestampLtz', 'nullable' => true, 'precision' => null, 'scale' => 9, 'maxSize' => null, 'objectType' => null, 'vectorDimensions' => null, 'vectorFormat' => null, 'sparse' => false],
            ['name' => 'IDS', 'type' => 'intervalDs', 'nullable' => true, 'precision' => 3, 'scale' => 2, 'maxSize' => null, 'objectType' => null, 'vectorDimensions' => null, 'vectorFormat' => null, 'sparse' => false],
            ['name' => 'IYM', 'type' => 'intervalYm', 'nullable' => true, 'precision' => 4, 'scale' => null, 'maxSize' => null, 'objectType' => null, 'vectorDimensions' => null, 'vectorFormat' => null, 'sparse' => false],
            ['name' => 'BF', 'type' => 'binaryFloat', 'nullable' => true, 'precision' => null, 'scale' => null, 'maxSize' => null, 'objectType' => null, 'vectorDimensions' => null, 'vectorFormat' => null, 'sparse' => false],
            ['name' => 'BD', 'type' => 'binaryDouble', 'nullable' => true, 'precision' => null, 'scale' => null, 'maxSize' => null, 'objectType' => null, 'vectorDimensions' => null, 'vectorFormat' => null, 'sparse' => false],
            ['name' => 'B', 'type' => 'boolean', 'nullable' => true, 'precision' => null, 'scale' => null, 'maxSize' => null, 'objectType' => null, 'vectorDimensions' => null, 'vectorFormat' => null, 'sparse' => false],
            ['name' => 'UR', 'type' => 'urowid', 'nullable' => true, 'precision' => null, 'scale' => null, 'maxSize' => null, 'objectType' => null, 'vectorDimensions' => null, 'vectorFormat' => null, 'sparse' => false],
            ['name' => 'CL', 'type' => 'clob', 'nullable' => true, 'precision' => null, 'scale' => null, 'maxSize' => null, 'objectType' => null, 'vectorDimensions' => null, 'vectorFormat' => null, 'sparse' => false],
            ['name' => 'NCL', 'type' => 'nClob', 'nullable' => true, 'precision' => null, 'scale' => null, 'maxSize' => null, 'objectType' => null, 'vectorDimensions' => null, 'vectorFormat' => null, 'sparse' => false],
            ['name' => 'BL', 'type' => 'blob', 'nullable' => true, 'precision' => null, 'scale' => null, 'maxSize' => null, 'objectType' => null, 'vectorDimensions' => null, 'vectorFormat' => null, 'sparse' => false],
        ]);
    });

    it('should be able to describe json vector object collection cursor and bfile fields', function (): void {
        $schema = strtoupper($this->config()->user);
        $cursor = $this->cursor(session(), <<<'SQL'
            select cast(null as json) j,
                   to_vector('[1,2,3]', 3, float32) v, to_vector('[1,2]', *, *) flexible,
                   to_vector('[10,[1],[1.0]]', 10, float64, sparse) sparse,
                   statement_point(1, 2, 'p') point, statement_numbers(1, 2) numbers,
                   cursor(select 1 from dual) nested, bfilename('NO_SUCH_DIRECTORY', 'x') locator
              from dual
            SQL);

        $columns = $cursor->columns();

        expect($columns)->toBe([
            ['name' => 'J', 'type' => 'json', 'nullable' => true, 'precision' => null, 'scale' => null, 'maxSize' => null, 'objectType' => null, 'vectorDimensions' => null, 'vectorFormat' => null, 'sparse' => false],
            ['name' => 'V', 'type' => 'vector', 'nullable' => true, 'precision' => null, 'scale' => null, 'maxSize' => null, 'objectType' => null, 'vectorDimensions' => 3, 'vectorFormat' => 'float32', 'sparse' => false],
            ['name' => 'FLEXIBLE', 'type' => 'vector', 'nullable' => true, 'precision' => null, 'scale' => null, 'maxSize' => null, 'objectType' => null, 'vectorDimensions' => null, 'vectorFormat' => null, 'sparse' => false],
            ['name' => 'SPARSE', 'type' => 'vector', 'nullable' => true, 'precision' => null, 'scale' => null, 'maxSize' => null, 'objectType' => null, 'vectorDimensions' => 10, 'vectorFormat' => 'float64', 'sparse' => true],
            ['name' => 'POINT', 'type' => 'object', 'nullable' => true, 'precision' => null, 'scale' => null, 'maxSize' => null, 'objectType' => "$schema.STATEMENT_POINT", 'vectorDimensions' => null, 'vectorFormat' => null, 'sparse' => false],
            ['name' => 'NUMBERS', 'type' => 'collection', 'nullable' => true, 'precision' => null, 'scale' => null, 'maxSize' => null, 'objectType' => "$schema.STATEMENT_NUMBERS", 'vectorDimensions' => null, 'vectorFormat' => null, 'sparse' => false],
            ['name' => 'NESTED', 'type' => 'refCursor', 'nullable' => true, 'precision' => null, 'scale' => null, 'maxSize' => null, 'objectType' => null, 'vectorDimensions' => null, 'vectorFormat' => null, 'sparse' => false],
            ['name' => 'LOCATOR', 'type' => 'bfile', 'nullable' => true, 'precision' => null, 'scale' => null, 'maxSize' => null, 'objectType' => null, 'vectorDimensions' => null, 'vectorFormat' => null, 'sparse' => false],
        ]);
    });

    it('should be able to describe long columns in the key case of the options', function (): void {
        $cursor = $this->cursor(
            session(),
            'select t.text, b.bytes from statement_longs t cross join statement_long_raws b',
            options: $this->options(keyCase: KeyCase::Lower),
        );

        $columns = $cursor->columns();

        expect($columns)->toBe([
            ['name' => 'text', 'type' => 'long', 'nullable' => true, 'precision' => null, 'scale' => null, 'maxSize' => null, 'objectType' => null, 'vectorDimensions' => null, 'vectorFormat' => null, 'sparse' => false],
            ['name' => 'bytes', 'type' => 'longRaw', 'nullable' => true, 'precision' => null, 'scale' => null, 'maxSize' => null, 'objectType' => null, 'vectorDimensions' => null, 'vectorFormat' => null, 'sparse' => false],
        ]);
    });
});

describe('closing the connection', function (): void {
    it('should not be able to call the connection', function (string $call): void {
        $connection = session(...$this->ownPool());

        $connection->close();

        expect(fn (): mixed => $connection->$call())->toThrow(UsageException::class, 'The Connection is closed.');
    })->with(['commit', 'rollback', 'serverVersion']);

    it('should not be able to run a statement', function (string $run): void {
        $connection = session(...$this->ownPool());

        $connection->close();

        expect(fn (): mixed => $connection->$run('select 1 from dual', [], $this->options()))->toThrow(UsageException::class, 'The Connection is closed.');
    })->with(['execute', 'query']);

    it('should not be able to run many rows', function (): void {
        $connection = session(...$this->ownPool());

        $connection->close();

        expect(fn (): ArrayDml => $connection->executeMany('insert into statement_rows (id) values (:id)', [['id' => 1]], $this->options()))
            ->toThrow(UsageException::class, 'The Connection is closed.');
    });

    it('should not be able to trace', function (): void {
        $connection = session(...$this->ownPool());

        $connection->close();

        expect(function () use ($connection): void {
            $connection->trace(new Tracing(module: 'after close'));
        })->toThrow(UsageException::class, 'The Connection is closed.');
    });

    it('should not be able to read a cursor with rows left', function (string $read): void {
        $connection = session(...$this->ownPool());
        $cursor = $this->cursor($connection, 'select level as n from dual connect by level <= 3', options: $this->options(fetchSize: 1));
        $cursor->fetchBatch();

        $connection->close();

        expect(fn (): mixed => $cursor->$read())->toThrow(UsageException::class, 'The Connection is closed.');
    })->with(['fetchBatch', 'columns']);

    it('should not be able to read a ref cursor', function (string $read): void {
        $connection = session(...$this->ownPool());
        $cursor = $connection->execute('begin open :o for select level as n from dual connect by level <= 3; end;', ['o' => new Out\RefCursor()], $this->options())->outValues()['o'][0] ?? null;
        assert($cursor instanceof Cursor);

        $connection->close();

        expect(fn (): mixed => $cursor->$read())->toThrow(UsageException::class, 'The Connection is closed.');
    })->with(['fetchBatch', 'columns']);

    it('should not be able to read a nested cursor', function (string $read): void {
        $connection = session(...$this->ownPool());
        $cursor = $this->cursor($connection, 'select cursor(select level as n from dual connect by level <= 3) as rows_of from dual')->fetchBatch()[0]['ROWS_OF'] ?? null;
        assert($cursor instanceof Cursor);

        $connection->close();

        expect(fn (): mixed => $cursor->$read())->toThrow(UsageException::class, 'The Connection is closed.');
    })->with(['fetchBatch', 'columns']);

    it('should not be able to read an implicit result', function (string $read): void {
        $connection = session(...$this->ownPool());
        [$result] = $connection->execute(
            'declare c sys_refcursor; begin open c for select level as n from dual connect by level <= 3; dbms_sql.return_result(c); end;',
            [],
            $this->options(),
        )->implicitResults();

        $connection->close();

        expect(fn (): mixed => $result->$read())->toThrow(UsageException::class, 'The Connection is closed.');
    })->with(['fetchBatch', 'columns']);

    it('should not be able to read a lob', function (string $read): void {
        $connection = session(...$this->ownPool());
        $lob = $this->cursor($connection, "select to_clob('text') as c from dual")->fetchBatch()[0]['C'] ?? null;
        assert($lob instanceof Locator);

        $connection->close();

        expect(fn (): mixed => $lob->$read())->toThrow(UsageException::class, 'The Connection is closed.');
    })->with(['type', 'size', 'readChunk']);
});

describe('failing statements', function (): void {
    it('should not be able to insert a duplicate key', function (): void {
        $sql = "insert into statement_codes (id, code) values (1, 'duplicate')";

        expect(fn (): Response => session()->execute($sql, [], $this->options()))
            ->toThrow(function (UniqueViolationException $thrown) use ($sql): void {
                expect($thrown->getCode())->toBe(1)
                    ->and($thrown->getMessage())->toStartWith('ORA-00001')
                    ->and($thrown->sql())->toBe($sql)
                    ->and($thrown->call())->toBeNull();
            });
    });

    it('keeps the ora 03301 line and the bound value out of a unique violation', function (): void {
        $connection = session(...$this->ownPool());
        $connection->execute('insert into statement_codes (id, code) values (:id, :code)', ['id' => 2, 'code' => 'zq39secret'], $this->options(autocommit: false));

        expect(fn (): Response => $connection->execute('insert into statement_codes (id, code) values (:id, :code)', ['id' => 3, 'code' => 'zq39secret'], $this->options(autocommit: false)))
            ->toThrow(function (UniqueViolationException $thrown): void {
                expect($thrown->getMessage())->toStartWith('ORA-00001')
                    ->not->toContain('ORA-03301')
                    ->not->toContain('zq39secret');
            });
    });

    it('should not be able to run invalid sql', function (string $sql, int $code, int $offset): void {
        expect(fn (): Response => session()->execute($sql, [], $this->options()))
            ->toThrow(function (QueryException $thrown) use ($sql, $code, $offset): void {
                expect($thrown::class)->toBe(QueryException::class)
                    ->and($thrown->getCode())->toBe($code)
                    ->and($thrown->offset())->toBe($offset)
                    ->and($thrown->sql())->toBe($sql);
            });
    })->with([
        'a misspelled keyword' => ['select 1 fro dual', 923, 13],
        'an unknown column' => ['select nosuchcolumn from dual', 904, 7],
    ]);
});

describe('compilation warnings', function (): void {
    it('should be able to warn of a unit that compiles with errors', function (): void {
        $execution = session()->execute('create or replace procedure invalid_unit is begin no_such_thing; end;', [], $this->options());

        expect($execution->warning())->toContain('compilation errors');
    });

    it('should be able to warn again when the same unit compiles with errors again', function (): void {
        $connection = session();
        $connection->execute('create or replace procedure invalid_unit is begin no_such_thing; end;', [], $this->options());

        $execution = $connection->execute('create or replace procedure invalid_unit is begin no_such_thing; end;', [], $this->options());

        expect($execution->warning())->toContain('compilation errors');
    });

    it('gives no warning for the statement after a compilation error', function (string $sql): void {
        $connection = session();
        $connection->execute('create or replace procedure invalid_unit is begin no_such_thing; end;', [], $this->options());

        $execution = $connection->execute($sql, [], $this->options());

        expect($execution->warning())->toBeNull();
    })->with([
        'select 1 from dual',
        'begin null; end;',
        'create or replace procedure invalid_unit is begin null; end;',
    ]);
});
