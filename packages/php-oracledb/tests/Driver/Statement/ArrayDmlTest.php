<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Tests\Driver\Statement\ArrayDmlTest;

use Rajska\Oracle\Database\Binds\In;
use Rajska\Oracle\Database\Binds\InOut;
use Rajska\Oracle\Database\Binds\Out;
use Rajska\Oracle\Database\Contracts\Driver\ArrayDml;
use Rajska\Oracle\Database\Contracts\Driver\Locator;
use Rajska\Oracle\Database\Exceptions\ArrayDmlFailedException;
use Rajska\Oracle\Database\Exceptions\QueryException;
use Rajska\Oracle\Database\Exceptions\UniqueViolationException;
use Rajska\Oracle\Database\Exceptions\UnsupportedException;
use Rajska\Oracle\Database\Exceptions\UsageException;
use Rajska\Oracle\Database\Tests\Driver\TestCase;

uses(TestCase::class);

beforeEach(function (): void {
    schema()->run('create type dml_point as object (x number, y number, label varchar2(30))');
    schema()->run('create type dml_polygon as object (name varchar2(50))');
    schema()->run('create type dml_tags as varray(10) of varchar2(100)');
    schema()->run('create type dml_numbers as table of number');
    schema()->run('create table dml_shapes (id number(10) primary key, center dml_point, tags dml_tags)');
    schema()->run("insert into dml_shapes values (1, dml_point(1.5, -2, 'center'), dml_tags('red', unistr('caf\\00e9')))");
    schema()->run('insert into dml_shapes values (2, null, null)');
    schema()->run('insert into dml_shapes values (3, dml_point(null, null, null), dml_tags())');
    schema()->run('create table dml_lobs (id number(10) primary key, label varchar2(50) not null, text_value clob, binary_value blob)');
    schema()->run("insert into dml_lobs values (1, 'small', unistr('Hello, LOB! A\\00e7\\00e3o \\65e5\\672c'), hextoraw('DEADBEEF'))");
    schema()->run("insert into dml_lobs values (2, 'empty', empty_clob(), empty_blob())");
    schema()->run("insert into dml_lobs values (3, 'null', null, null)");
    schema()->run('create global temporary table dml_bind_rows (id number(10)) on commit delete rows');
    schema()->run(<<<'SQL'
        create function dml_text_length(p_text clob) return number is
        begin
            return dbms_lob.getlength(p_text);
        end;
        SQL);
    schema()->run(<<<'SQL'
        create package dml_object as
            type t_number_map is table of number index by pls_integer;
            procedure move_point(io_point in out dml_point, p_dx number, p_dy number);
            function sum_numbers(p_numbers dml_numbers) return number;
            function sum_map(p_map t_number_map) return number;
        end;
        SQL);
    schema()->run(<<<'SQL'
        create package body dml_object as
            procedure move_point(io_point in out dml_point, p_dx number, p_dy number) is
            begin
                io_point.x := io_point.x + p_dx;
                io_point.y := io_point.y + p_dy;
            end;

            function sum_numbers(p_numbers dml_numbers) return number is
                l_sum number := 0;
            begin
                for i in 1 .. p_numbers.count loop
                    l_sum := l_sum + p_numbers(i);
                end loop;
                return l_sum;
            end;

            function sum_map(p_map t_number_map) return number is
                l_sum number := 0;
                l_key pls_integer := p_map.first;
            begin
                while l_key is not null loop
                    l_sum := l_sum + p_map(l_key);
                    l_key := p_map.next(l_key);
                end loop;
                return l_sum;
            end;
        end;
        SQL);
    schema()->run(<<<'SQL'
        create table batch_rows (
            id number(10) primary key,
            code varchar2(10) not null unique,
            qty number(10) not null check (qty >= 0)
        )
        SQL);
    schema()->run('create table tx_rows (id number(10) primary key, qty number(10), note varchar2(100))');
});

describe('binding rows', function (): void {
    it('should be able to bind each row by name whatever the order and case of its keys', function (): void {
        session()->executeMany('insert into batch_rows (id, code, qty) values (:id, :code, :qty)', [
            ['id' => 1, 'code' => 'one', 'qty' => 10],
            ['QTY' => 20, 'Id' => 2, 'code' => 'two'],
        ], $this->options());

        expect(otherSession()->select('select id, code, qty from batch_rows order by id')->all())
            ->toBe([['ID' => 1, 'CODE' => 'one', 'QTY' => 10], ['ID' => 2, 'CODE' => 'two', 'QTY' => 20]]);
    });

    it('should be able to bind a long string down a column as a clob', function (): void {
        $arrayDml = session()->executeMany('begin :length := dml_text_length(:text); end;', [
            ['text' => 'short', 'length' => new Out\Number()],
            ['text' => str_repeat('é', 20000), 'length' => new Out\Number()],
            ['text' => '', 'length' => new Out\Number()],
            ['text' => null, 'length' => new Out\Number()],
        ], $this->options());

        expect($arrayDml->outValues())->toBe(['length' => [[5], [20000], [null], [null]]]);
    });

    it('should be able to bind nulls with the type of their column', function (): void {
        session()->executeMany('insert into tx_rows (id, qty, note) values (:id, :qty, :note)', [
            ['id' => 1, 'qty' => null, 'note' => null],
            ['id' => 2.0, 'qty' => 5, 'note' => null],
            ['id' => 3, 'qty' => null, 'note' => null],
        ], $this->options());

        expect(otherSession()->select('select id, qty, note from tx_rows order by id')->all())
            ->toBe([['ID' => 1, 'QTY' => null, 'NOTE' => null], ['ID' => 2, 'QTY' => 5, 'NOTE' => null], ['ID' => 3, 'QTY' => null, 'NOTE' => null]]);
    });

    it('should be able to bind the ints and floats of one column as an exact number', function (): void {
        $arrayDml = session()->executeMany('begin :copy := :n; end;', [
            ['n' => 1, 'copy' => new Out\Number()],
            ['n' => 0.1, 'copy' => new Out\Number()],
            ['n' => null, 'copy' => new Out\Number()],
        ], $this->options());

        expect($arrayDml->outValues())->toBe(['copy' => [[1], ['0.1'], [null]]]);
    });

    it('should be able to bind objects collections and associative arrays per row', function (): void {
        $arrayDml = session()->executeMany('begin dml_object.move_point(:point, 1, 2); :sum := dml_object.sum_numbers(:numbers) + dml_object.sum_map(:map); end;', [
            [
                'point' => new InOut\Struct('dml_point', ['x' => 1, 'y' => 1, 'label' => 'p1']),
                'numbers' => new In\Collection('dml_numbers', [1]),
                'map' => new In\Indexed('dml_object.t_number_map', [-1 => 1]),
                'sum' => new Out\Number(),
            ],
            [
                'point' => new InOut\Struct('dml_point', ['x' => 2, 'y' => 2, 'label' => 'p2']),
                'numbers' => new In\Collection('dml_numbers', [1, 2]),
                'map' => new In\Indexed('dml_object.t_number_map', [-2 => 2]),
                'sum' => new Out\Number(),
            ],
            [
                'point' => new InOut\Struct('dml_point', ['x' => 3, 'y' => 3, 'label' => 'p3']),
                'numbers' => new In\Collection('dml_numbers', [1, 2, 3]),
                'map' => new In\Indexed('dml_object.t_number_map', [-3 => 3]),
                'sum' => new Out\Number(),
            ],
        ], $this->options());

        expect($arrayDml->outValues())->toBe([
            'point' => [[['X' => 2, 'Y' => 3, 'LABEL' => 'p1']], [['X' => 3, 'Y' => 4, 'LABEL' => 'p2']], [['X' => 4, 'Y' => 5, 'LABEL' => 'p3']]],
            'sum' => [[2], [5], [9]],
        ]);
    });

    it('should not be able to change the object type down a column', function (): void {
        $rows = [
            [
                'point' => new InOut\Struct('dml_point', ['x' => 1, 'y' => 1, 'label' => 'p1']),
                'numbers' => new In\Collection('dml_numbers', [1]),
                'map' => new In\Indexed('dml_object.t_number_map', [-1 => 1]),
                'sum' => new Out\Number(),
            ],
            [
                'point' => new InOut\Struct('dml_polygon', null),
                'numbers' => new In\Collection('dml_numbers', [1, 2]),
                'map' => new In\Indexed('dml_object.t_number_map', [-2 => 2]),
                'sum' => new Out\Number(),
            ],
        ];

        expect(fn (): ArrayDml => session()->executeMany('begin dml_object.move_point(:point, 1, 2); :sum := dml_object.sum_numbers(:numbers) + dml_object.sum_map(:map); end;', $rows, $this->options()))
            ->toThrow(UsageException::class, "Row 1, bind 'point': InOut\\Struct('dml_polygon'), but row 0 made the column InOut\\Struct('dml_point');");
    });
});

describe('failing rows', function (): void {
    it('reports every failing row in one exception', function (): void {
        $sql = 'insert into batch_rows (id, code, qty) values (:id, :code, :qty)';
        $rows = [
            ['id' => 1, 'code' => 'c1', 'qty' => 1],
            ['id' => 2, 'code' => 'c2', 'qty' => 2],
            ['id' => 3, 'code' => 'c3', 'qty' => 3],
            ['id' => 1, 'code' => 'c4', 'qty' => 4],
            ['id' => 5, 'code' => 'c5', 'qty' => 5],
            ['id' => 6, 'code' => null, 'qty' => 6],
            ['id' => 7, 'code' => 'c7', 'qty' => 7],
            ['id' => 8, 'code' => 'c8', 'qty' => -1],
            ['id' => 9, 'code' => 'c9', 'qty' => 9],
            ['id' => 10, 'code' => 'c10', 'qty' => 10],
        ];

        expect(fn (): ArrayDml => session()->executeMany($sql, $rows, $this->options()))
            ->toThrow(function (ArrayDmlFailedException $thrown) use ($sql): void {
                [$duplicateId, $missingCode, $negativeQty] = $thrown->rows();

                expect($thrown->rows())->toHaveCount(3)
                    ->and($thrown->getCode())->toBe(1)
                    ->and($thrown->getMessage())->toStartWith('3 of 10 rows failed; first: row 3: ORA-00001: ')
                    ->and($thrown->sql())->toBe($sql)
                    ->and($duplicateId)->toMatchObject(['index' => 3, 'code' => 1])
                    ->and($duplicateId->message)->toStartWith('ORA-00001: ')
                    ->and($missingCode)->toMatchObject(['index' => 5, 'code' => 1400])
                    ->and($missingCode->message)->toStartWith('ORA-01400: ')
                    ->and($negativeQty)->toMatchObject(['index' => 7, 'code' => 2290])
                    ->and($negativeQty->message)->toStartWith('ORA-02290: ');
            });
    });

    it('applies none of the rows under autocommit when some fail', function (): void {
        $connection = session();
        $rows = [['id' => 1, 'code' => 'c1', 'qty' => 1], ['id' => 2, 'code' => 'c2', 'qty' => 2], ['id' => 1, 'code' => 'c3', 'qty' => 3]];

        expect(fn (): ArrayDml => $connection->executeMany('insert into batch_rows (id, code, qty) values (:id, :code, :qty)', $rows, $this->options()))
            ->toThrow(ArrayDmlFailedException::class)
            ->and($this->value($connection, 'select count(*) from batch_rows'))->toBe(0);
    });

    it('keeps the earlier work of a transaction uncommitted when rows fail', function (): void {
        $rows = [['id' => 1, 'code' => 'c1', 'qty' => 1], ['id' => 1, 'code' => 'c2', 'qty' => 2]];
        $connection = session();
        $connection->execute('insert into tx_rows (id) values (1)', [], $this->options(autocommit: false));

        expect(fn (): ArrayDml => $connection->executeMany('insert into batch_rows (id, code, qty) values (:id, :code, :qty)', $rows, $this->options(autocommit: false)))
            ->toThrow(ArrayDmlFailedException::class)
            ->and($this->value($connection, 'select count(*) from batch_rows'))->toBe(0)
            ->and($this->value($connection, 'select count(*) from tx_rows'))->toBe(1)
            ->and('tx_rows')->toHaveRowCount(0);
    });

    it('reports rows that are only duplicates as failing rows', function (): void {
        $rows = [
            ['id' => 1, 'code' => 'c1', 'qty' => 1],
            ['id' => 1, 'code' => 'c2', 'qty' => 2],
            ['id' => 3, 'code' => 'c3', 'qty' => 3],
            ['id' => 4, 'code' => 'c1', 'qty' => 4],
        ];

        expect(fn (): ArrayDml => session()->executeMany('insert into batch_rows (id, code, qty) values (:id, :code, :qty)', $rows, $this->options()))
            ->toThrow(function (ArrayDmlFailedException $thrown): void {
                [$duplicateId, $duplicateCode] = $thrown->rows();

                expect($thrown::class)->toBe(ArrayDmlFailedException::class)
                    ->and($thrown->rows())->toHaveCount(2)
                    ->and($duplicateId)->toMatchObject(['index' => 1, 'code' => 1])
                    ->and($duplicateCode)->toMatchObject(['index' => 3, 'code' => 1]);
            });
    });

    it('applies nothing when a block fails at a row', function (bool $autocommit): void {
        $connection = session();
        $rows = [['id' => 1], ['id' => 2], ['id' => 1], ['id' => 3]];

        expect(fn (): ArrayDml => $connection->executeMany('begin insert into tx_rows (id) values (:id); end;', $rows, $this->options(autocommit: $autocommit)))
            ->toThrow(UniqueViolationException::class, 'ORA-00001: ')
            ->and($this->value($connection, 'select count(*) from tx_rows'))->toBe(0);
    })->with(['under autocommit' => [true], 'inside a transaction' => [false]]);

    it('applies nothing when more rows fail than the server lists', function (): void {
        $connection = session();
        // One shared array for every failing row: little memory.
        $rows = [['id' => 1, 'code' => 'c1', 'qty' => 1], ...array_fill(0, 65536, ['id' => 2, 'code' => 'c2', 'qty' => -1])];

        expect(fn (): ArrayDml => $connection->executeMany('insert into batch_rows (id, code, qty) values (:id, :code, :qty)', $rows, $this->options()))
            ->toThrow(function (QueryException $thrown): void {
                expect($thrown)->not->toBeInstanceOf(ArrayDmlFailedException::class)
                    ->and($thrown->getMessage())->toBe('65536 of 65537 rows failed, more than the 65535 the server lists; none was applied.');
            })
            ->and($this->value($connection, 'select count(*) from batch_rows'))->toBe(0);
    });
});

describe('returning values', function (): void {
    it('gives one list of returned values per row in order', function (): void {
        $inserted = session()->executeMany('insert into dml_bind_rows (id) values (:id) returning id * 10 into :tenfold', [
            ['id' => 1, 'tenfold' => new Out\Number()],
            ['id' => 2, 'tenfold' => new Out\Number()],
            ['id' => 3, 'tenfold' => new Out\Number()],
        ], $this->options());

        expect($inserted->rowCount())->toBe(3)
            ->and($inserted->outValues())->toBe(['tenfold' => [[10], [20], [30]]]);
    });

    it('gives one list of returned values per row, empty for a row that touched none', function (): void {
        $connection = session();
        $connection->executeMany('insert into batch_rows (id, code, qty) values (:id, :code, :qty)', [
            ['id' => 1, 'code' => 'c1', 'qty' => 1],
            ['id' => 2, 'code' => 'c2', 'qty' => 2],
            ['id' => 3, 'code' => 'c3', 'qty' => 3],
            ['id' => 4, 'code' => 'c4', 'qty' => 4],
        ], $this->options());

        $updated = $connection->executeMany('update batch_rows set qty = qty + 1 where id >= :low returning id into :ids', [
            ['low' => 3, 'ids' => new Out\Number()],
            ['low' => 9, 'ids' => new Out\Number()],
            ['low' => 1, 'ids' => new Out\Number()],
        ], $this->options());

        [$first, $second, $third] = $updated->outValues()['ids'] ?? [];
        expect($updated->rowCount())->toBe(6)
            ->and($first)->toEqualCanonicalizing([3, 4])
            ->and($second)->toBeEmpty()
            ->and($third)->toEqualCanonicalizing([1, 2, 3, 4]);
    });

    it('gives one list of lobs per row', function (): void {
        $lobs = session()->executeMany('update dml_lobs set label = label where id = :id returning text_value, binary_value into :t, :b', [
            ['id' => 1, 't' => new Out\Clob(), 'b' => new Out\Blob()],
            ['id' => 3, 't' => new Out\Clob(), 'b' => new Out\Blob()],
            ['id' => 0, 't' => new Out\Clob(), 'b' => new Out\Blob()],
            ['id' => 2, 't' => new Out\Clob(), 'b' => new Out\Blob()],
        ], $this->options(autocommit: false));

        [[$text], [$nullText], $noText, [$emptyText]] = $lobs->outValues()['t'] ?? [];
        [[$bytes], [$nullBytes], $noBytes, [$emptyBytes]] = $lobs->outValues()['b'] ?? [];
        assert($text instanceof Locator && $emptyText instanceof Locator && $bytes instanceof Locator && $emptyBytes instanceof Locator);
        expect($lobs->rowCount())->toBe(3)
            ->and($text->readChunk())->toBe("Hello, LOB! A\u{e7}\u{e3}o \u{65e5}\u{672c}")
            ->and($nullText)->toBeNull()
            ->and($noText)->toBeEmpty()
            ->and($emptyText->readChunk())->toBeEmpty()
            ->and($bytes->readChunk())->toBe("\xDE\xAD\xBE\xEF")
            ->and($nullBytes)->toBeNull()
            ->and($noBytes)->toBeEmpty()
            ->and($emptyBytes->readChunk())->toBeEmpty();
    });

    it('gives one list of objects and collections per row', function (): void {
        $shapes = session()->executeMany('update dml_shapes set id = id where id = :id returning center, tags into :center, :tags', [
            ['id' => 1, 'center' => new Out\Struct('dml_point'), 'tags' => new Out\Collection('dml_tags')],
            ['id' => 2, 'center' => new Out\Struct('dml_point'), 'tags' => new Out\Collection('dml_tags')],
            ['id' => 0, 'center' => new Out\Struct('dml_point'), 'tags' => new Out\Collection('dml_tags')],
            ['id' => 3, 'center' => new Out\Struct('dml_point'), 'tags' => new Out\Collection('dml_tags')],
        ], $this->options(autocommit: false));

        expect($shapes->rowCount())->toBe(3)
            ->and($shapes->outValues())->toBe([
                'center' => [[['X' => '1.5', 'Y' => -2, 'LABEL' => 'center']], [null], [], [['X' => null, 'Y' => null, 'LABEL' => null]]],
                'tags' => [[['red', "caf\u{e9}"]], [null], [], [[]]],
            ]);
    });

    it('gives one out value of a block per row in order', function (): void {
        $arrayDml = session()->executeMany('begin :doubled := :n * 2; :name := :prefix || :n; end;', [
            ['n' => 1, 'doubled' => new Out\Number(), 'prefix' => 'a', 'name' => new Out\Varchar()],
            ['n' => 2, 'doubled' => new Out\Number(), 'prefix' => 'b', 'name' => new Out\Varchar()],
            ['n' => 3, 'doubled' => new Out\Number(), 'prefix' => 'c', 'name' => new Out\Varchar()],
        ], $this->options());

        expect($arrayDml->rowCount())->toBe(0)
            ->and($arrayDml->outValues())->toBe(['doubled' => [[2], [4], [6]], 'name' => [['a1'], ['b2'], ['c3']]]);
    });
});

describe('refusals', function (): void {
    it('should not be able to run rows with a mistake', function (string $sql, array $rows, string $message): void {
        // @phpstan-ignore argument.type (what a caller without static analysis may pass)
        expect(fn (): ArrayDml => session()->executeMany($sql, $rows, $this->options()))->toThrow(UsageException::class, $message);
    })->with([
        'different keys' => [
            'insert into batch_rows (id, code, qty) values (:id, :code, :qty)',
            [['id' => 1, 'code' => 'a', 'qty' => 1], ['id' => 2, 'code' => 'b']],
            "Row 1 has no bind 'qty', which row 0 has; every row needs the same keys.",
        ],
        'an extra key' => [
            'insert into batch_rows (id, code, qty) values (:id, :code, :qty)',
            [['id' => 1, 'code' => 'a', 'qty' => 1], ['id' => 2, 'code' => 'a', 'qty' => 1, 'note' => 'x']],
            "Row 1 has a bind 'note', which row 0 has not; every row needs the same keys.",
        ],
        'an int and a string' => [
            'insert into batch_rows (id, code, qty) values (:id, :code, :qty)',
            [['id' => 1, 'code' => 'a', 'qty' => 1], ['id' => '2', 'code' => 'a', 'qty' => 1]],
            "Row 1, bind 'id': a string, but row 0 made the column a NUMBER (int or float); a column takes one type (an int and a float mix as NUMBER).",
        ],
        'a string and a bool' => [
            'insert into batch_rows (id, code, qty) values (:id, :code, :qty)',
            [['id' => 1, 'code' => null, 'qty' => 1], ['id' => 2, 'code' => 'b', 'qty' => 1], ['id' => 3, 'code' => true, 'qty' => 1]],
            "Row 2, bind 'code': a bool, but row 1 made the column a string; a column takes one type (an int and a float mix as NUMBER).",
        ],
        'a typed class changing' => [
            'insert into batch_rows (id, code, qty) values (:id, :code, :qty)',
            [['id' => new In\Number(1), 'code' => 'a', 'qty' => 1], ['id' => new In\Varchar('2'), 'code' => 'a', 'qty' => 1]],
            "Row 1, bind 'id': In\\Varchar, but row 0 made the column In\\Number; a column takes one type (an int and a float mix as NUMBER).",
        ],
        'a typed direction changing' => [
            'begin :x := :x; end;',
            [['x' => new InOut\Number(1)], ['x' => new In\Number(2)]],
            "Row 1, bind 'x': In\\Number, but row 0 made the column InOut\\Number; a column takes one type (an int and a float mix as NUMBER).",
        ],
        'a plain value in a typed column' => [
            'insert into batch_rows (id, code, qty) values (:id, :code, :qty)',
            [['id' => new In\Number(1), 'code' => 'a', 'qty' => 1], ['id' => 2, 'code' => 'a', 'qty' => 1]],
            "Row 1, bind 'id': an int, but row 0 made the column In\\Number; a column takes one type (an int and a float mix as NUMBER).",
        ],
        'a plain null in a typed column' => [
            'insert into batch_rows (id, code, qty) values (:id, :code, :qty)',
            [['id' => null, 'code' => 'a', 'qty' => 1], ['id' => new In\Number(2), 'code' => 'a', 'qty' => 1]],
            "Row 0, bind 'id': a plain null in a column of In\\Number; bind the NULL with that typed bind too.",
        ],
        'a ref cursor out bind' => [
            'begin open :c for select 1 from dual; end;',
            [['c' => new Out\RefCursor()]],
            "Row 0, bind 'c': runMany() cannot bring back a REF CURSOR; run the block with run() for each row.",
        ],
        'a query' => [
            'select :id from dual',
            [['id' => 1]],
            'runMany() runs DML or PL/SQL, and this statement is a query; read rows with select().',
        ],
        'a bind error' => [
            'insert into batch_rows (id, code, qty) values (:id, :code, :qty)',
            [['id' => 1, 'code' => 'a', 'qty' => 1], ['id' => [2], 'code' => 'a', 'qty' => 1]],
            "Row 1: Bind 'id': an array does not bind by itself; use In\\Json or a typed bind.",
        ],
        'a missing placeholder' => [
            'insert into batch_rows (id, code, qty) values (:id, :code, :qty)',
            [['id' => 1, 'code' => 'a']],
            "Placeholder :QTY has no bind; add it to the binds, keyed 'qty'.",
        ],
        'a row that is not an array' => [
            'insert into batch_rows (id, code, qty) values (:id, :code, :qty)',
            [['id' => 1, 'code' => 'a', 'qty' => 1], 2],
            'Row 1 is not an array; each row is an array of binds keyed by placeholder name.',
        ],
    ]);

    it('should not be able to bind a placeholder written twice', function (): void {
        expect(fn (): ArrayDml => session()->executeMany('insert into batch_rows (id, code, qty) values (:id, :code, :id)', [['id' => 1, 'code' => 'a']], $this->options()))
            ->toThrow(UnsupportedException::class, 'runMany() cannot bind a placeholder written more than once in the SQL yet; give each occurrence a name of its own.');
    });

    it('undoes the rows of a block that returns implicit results', function (bool $autocommit): void {
        $connection = session();
        $block = 'declare c sys_refcursor; begin insert into tx_rows (id) values (:id); open c for select :id from dual; dbms_sql.return_result(c); end;';

        expect(fn (): ArrayDml => $connection->executeMany($block, [['id' => 1], ['id' => 2]], $this->options(autocommit: $autocommit)))
            ->toThrow(UsageException::class, "runMany() cannot return Implicit results (DBMS_SQL.RETURN_RESULT); run the block with run() for each row. The block's rows are undone.")
            ->and($this->value($connection, 'select count(*) from tx_rows'))->toBe(0);
    })->with(['under autocommit' => [true], 'inside a transaction' => [false]]);
});
