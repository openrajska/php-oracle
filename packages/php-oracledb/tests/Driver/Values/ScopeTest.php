<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Tests\Driver\Values\ScopeTest;

use Rajska\Oracle\Database\Binds\Bindable;
use Rajska\Oracle\Database\Binds\In;
use Rajska\Oracle\Database\Binds\InOut;
use Rajska\Oracle\Database\Binds\Out;
use Rajska\Oracle\Database\Contracts\Driver\Cursor;
use Rajska\Oracle\Database\Exceptions\UnsupportedException;
use Rajska\Oracle\Database\Tests\Driver\TestCase;

uses(TestCase::class);

beforeEach(function (): void {
    schema()->run('create table scope_long_rows (id number(10) primary key, text long)');
    schema()->run('create table scope_long_raw_rows (id number(10) primary key, bytes long raw)');
});

dataset('unreadable column descriptions', [
    'a bfile' => ["select bfilename('NO_SUCH_DIRECTORY', 'x') v from dual", 'bfile', null],
    'an xmltype' => ["select xmltype('<a>1</a>') v from dual", 'xmltype', null],
    'a null xmltype' => ["select case when 1 = 0 then xmltype('<a>1</a>') end v from dual", 'xmltype', null],
    'an anydata' => ['select sys.anydata.convertnumber(5) v from dual', 'object', 'SYS.ANYDATA'],
]);

dataset('unreadable columns', [
    'a bfile' => ["select bfilename('NO_SUCH_DIRECTORY', 'x') v from dual", 'BFILE'],
    'an xmltype' => ["select xmltype('<a>1</a>') v from dual", 'XMLTYPE'],
    'a null xmltype' => ["select case when 1 = 0 then xmltype('<a>1</a>') end v from dual", 'XMLTYPE'],
    'an anydata' => ['select sys.anydata.convertnumber(5) v from dual', 'SYS.ANYDATA'],
]);

describe('long columns', function (): void {
    it('should be able to write a varchar bind of up to 32767 bytes to a long column', function (int $bytes): void {
        $session = session();
        $text = str_repeat('ç', intdiv($bytes, 2)) . str_repeat('x', $bytes % 2);

        $session->execute('insert into scope_long_rows (id, text) values (1, :text)', ['text' => new In\Varchar($text)], $this->options());

        expect($this->rows($session, 'select text from scope_long_rows'))->toBe([['TEXT' => $text]]);
    })->with([1, 4000, 32767]);

    it('should be able to write a string of up to 32767 bytes to a long column', function (int $bytes): void {
        $session = session();
        $text = str_repeat('ç', intdiv($bytes, 2)) . str_repeat('x', $bytes % 2);

        $session->execute('insert into scope_long_rows (id, text) values (1, :text)', ['text' => $text], $this->options());

        expect($this->rows($session, 'select text from scope_long_rows'))->toBe([['TEXT' => $text]]);
    })->with([1, 4000, 32767]);

    it('should be able to write a raw bind of up to 32767 bytes to a long raw column', function (int $bytes): void {
        $session = session();
        $binary = substr(str_repeat("\x00\xff\x7f", $bytes), 0, $bytes);

        $session->execute('insert into scope_long_raw_rows (id, bytes) values (1, :bytes)', ['bytes' => new In\Raw($binary)], $this->options());

        expect($this->rows($session, 'select bytes from scope_long_raw_rows'))->toBe([['BYTES' => $binary]]);
    })->with([1, 4000, 32767]);

    it('should not be able to bind more than 32767 bytes to a long column', function (Bindable $bind, string $fix): void {
        expect(fn (): mixed => session()->execute('insert into scope_long_rows (id, text) values (1, :v)', ['v' => $bind], $this->options()))
            ->toThrow(function (UnsupportedException $unsupportedException) use ($fix): void {
                expect($unsupportedException->getMessage())->toContain("Bind 'v'")->toContain($fix)->toContain('more than 32767 bytes');
            });
    })->with([
        'a varchar' => [new In\Varchar(str_repeat('a', 32768)), 'over 32767 bytes; bind it with In\Clob'],
        'an nvarchar' => [new In\NVarchar(str_repeat('a', 32768)), 'over 32767 bytes; bind it with In\Clob'],
        'an in out varchar' => [new InOut\Varchar(str_repeat('a', 32768)), 'over 32767 bytes; bind it with In\Clob'],
        'a raw' => [new In\Raw(str_repeat("\x00", 32768)), 'over 32767; bind them with In\Blob'],
    ]);
});

describe('unreadable column types', function (): void {
    it('should be able to describe the column of a query', function (string $sql, string $type, string | null $objectType): void {
        $cursor = $this->cursor(session(), $sql);

        $column = $cursor->columns()[0];

        expect([$column['name'], $column['type'], $column['objectType']])->toBe(['V', $type, $objectType]);
    })->with('unreadable column descriptions');

    it('should be able to describe the column of a ref cursor', function (string $sql, string $type, string | null $objectType): void {
        $cursor = session()->execute("begin open :c for $sql; end;", ['c' => new Out\RefCursor()], $this->options())->outValues()['c'][0];
        assert($cursor instanceof Cursor);

        $column = $cursor->columns()[0];

        expect([$column['name'], $column['type'], $column['objectType']])->toBe(['V', $type, $objectType]);
    })->with('unreadable column descriptions');

    it('should be able to describe the column of a nested cursor', function (string $sql, string $type, string | null $objectType): void {
        $parent = $this->cursor(session(), "select cursor($sql) nested from dual");
        $cursor = $parent->fetchBatch()[0]['NESTED'];
        assert($cursor instanceof Cursor);

        $column = $cursor->columns()[0];

        expect([$column['name'], $column['type'], $column['objectType']])->toBe(['V', $type, $objectType]);
    })->with('unreadable column descriptions');

    it('should not be able to fetch the column from a query', function (string $sql, string $name): void {
        $session = session();
        $cursor = $this->cursor($session, $sql);

        expect(fn (): array => $cursor->fetchBatch())->toThrow(function (UnsupportedException $unsupportedException) use ($name): void {
            expect($unsupportedException->getMessage())->toContain('Column V')->toContain($name);
        })
            ->and($this->value($session, 'select 1 from dual'))->toBe(1);
    })->with('unreadable columns');

    it('should not be able to fetch the column from a ref cursor', function (string $sql, string $name): void {
        $session = session();
        $cursor = $session->execute("begin open :c for $sql; end;", ['c' => new Out\RefCursor()], $this->options())->outValues()['c'][0];
        assert($cursor instanceof Cursor);

        expect(fn (): array => $cursor->fetchBatch())->toThrow(function (UnsupportedException $unsupportedException) use ($name): void {
            expect($unsupportedException->getMessage())->toContain('Column V')->toContain($name);
        })
            ->and($this->value($session, 'select 1 from dual'))->toBe(1);
    })->with('unreadable columns');

    it('should not be able to fetch the column from a nested cursor', function (string $sql, string $name): void {
        $session = session();
        $parent = $this->cursor($session, "select cursor($sql) nested from dual");
        $cursor = $parent->fetchBatch()[0]['NESTED'];
        assert($cursor instanceof Cursor);

        expect(fn (): array => $cursor->fetchBatch())->toThrow(function (UnsupportedException $unsupportedException) use ($name): void {
            expect($unsupportedException->getMessage())->toContain('Column V')->toContain($name);
        })
            ->and($this->value($session, 'select 1 from dual'))->toBe(1);
    })->with('unreadable columns');

    it('should be able to fetch an empty result', function (string $sql): void {
        $cursor = $this->cursor(session(), "$sql where 1 = 0");

        $rows = $cursor->fetchBatch();

        expect($rows)->toBeEmpty();
    })->with([
        "select bfilename('NO_SUCH_DIRECTORY', 'x') v from dual",
        "select xmltype('<a>1</a>') v from dual",
        "select case when 1 = 0 then xmltype('<a>1</a>') end v from dual",
        'select sys.anydata.convertnumber(5) v from dual',
    ]);
});

describe('anydata', function (): void {
    it('should be able to read a null anydata as null', function (): void {
        $rows = $this->rows(session(), 'select case when 1 = 0 then sys.anydata.convertnumber(5) end v from dual');

        expect($rows)->toBe([['V' => null]]);
    });

    it('never shows the value when a fetch fails', function (): void {
        expect(fn (): array => $this->rows(session(), 'select sys.anydata.convertvarchar2(:v) v from dual', ['v' => 'secret']))
            ->toThrow(function (UnsupportedException $unsupportedException): void {
                expect($unsupportedException->getMessage())->toContain('SYS.ANYDATA')->not->toContain('secret');
            });
    });

    it('should not be able to bind an anydata', function (Bindable $bind): void {
        $session = session();

        expect(fn (): mixed => $session->execute('begin :v := :v; end;', ['v' => $bind], $this->options()))
            ->toThrow(function (UnsupportedException $unsupportedException): void {
                expect($unsupportedException->getMessage())->toContain("Bind 'v'")->toContain('SYS.ANYDATA is an opaque type');
            })
            ->and($this->value($session, 'select 1 from dual'))->toBe(1);
    })->with([
        'an in bind' => [new In\Struct('SYS.ANYDATA', [])],
        'an out bind' => [new Out\Struct('sys.anydata')],
    ]);
});
