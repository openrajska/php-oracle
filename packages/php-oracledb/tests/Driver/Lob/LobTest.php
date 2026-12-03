<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Tests\Driver\Lob\LobTest;

use Rajska\Oracle\Database\Binds\Out;
use Rajska\Oracle\Database\Contracts\Driver\Cursor;
use Rajska\Oracle\Database\Contracts\Driver\Locator;
use Rajska\Oracle\Database\DataType\Type;
use Rajska\Oracle\Database\Exceptions\UsageException;
use Rajska\Oracle\Database\Statement\LobMode;
use Rajska\Oracle\Database\Statement\ValueMapping;
use Rajska\Oracle\Database\Tests\Driver\TestCase;
use Throwable;

uses(TestCase::class);

beforeEach(function (): void {
    schema()->run(<<<'SQL'
        create table lob_reads (
            id number(10) primary key,
            label varchar2(50) not null,
            text_value clob,
            binary_value blob
        )
        SQL);
    schema()->run("insert into lob_reads values (1, 'small', unistr('Hello, LOB! A\\00e7\\00e3o \\65e5\\672c'), hextoraw('DEADBEEF'))");
    schema()->run("insert into lob_reads values (2, 'empty', empty_clob(), empty_blob())");
    schema()->run("insert into lob_reads values (3, 'null', null, null)");
    schema()->run(<<<'SQL'
        declare
            l_text clob;
            l_binary blob;
            l_buffer varchar2(32767);
            l_hex varchar2(32767);
        begin
            insert into lob_reads values (4, 'large', empty_clob(), empty_blob())
            returning text_value, binary_value into l_text, l_binary;
            for i in 1 .. 262144 loop
                l_buffer := l_buffer || lpad(i, 8, '0') || ' ' || unistr('a\00e7\00e3o caf\00e9 \65e5\672c') || ' ' || rpad('x', 41, 'x') || chr(10);
                if mod(i, 400) = 0 or i = 262144 then
                    dbms_lob.writeappend(l_text, length(l_buffer), l_buffer);
                    l_buffer := null;
                end if;
            end loop;
            for k in 0 .. 8191 loop
                l_hex := l_hex || to_char(mod(k, 256), 'FM0X');
            end loop;
            for i in 1 .. 2048 loop
                dbms_lob.writeappend(l_binary, 8192, hextoraw(l_hex));
            end loop;
        end;
        SQL);
});

describe('reading lobs', function (): void {
    it('should be able to read the type and size of a lob', function (string $sql, Type $type, int $size): void {
        $lob = $this->value(session(), $sql);
        assert($lob instanceof Locator);

        expect($lob->type())->toBe($type)
            ->and($lob->size())->toBe($size);
    })->with([
        ['select text_value from lob_reads where id = 1', Type::Clob, 19],
        ['select binary_value from lob_reads where id = 1', Type::Blob, 4],
        'an NCLOB, sized in UCS-2 code units' => ["select to_nclob(unistr('A\\00e7\\00e3o \\65e5\\672c \\D83D\\DE00')) from dual", Type::NClob, 10],
        ["select to_clob('a') from dual", Type::Clob, 1],
        ["select to_blob(hextoraw('ff')) from dual", Type::Blob, 1],
    ]);

    it('should be able to read the contents of a lob', function (string $sql, string $contents): void {
        $lob = $this->value(session(), $sql);

        expect(read($lob))->toBe($contents);
    })->with([
        ['select text_value from lob_reads where id = 1', 'Hello, LOB! Ação 日本'],
        ['select binary_value from lob_reads where id = 1', "\xde\xad\xbe\xef"],
        ["select to_nclob(unistr('A\\00e7\\00e3o \\65e5\\672c \\D83D\\DE00')) from dual", "Ação 日本 \u{1f600}"],
        ["select to_clob('a') from dual", 'a'],
        ["select to_blob(hextoraw('ff')) from dual", "\xff"],
    ]);

    it('should be able to read a null lob as null', function (string $column): void {
        $value = $this->value(session(), "select $column from lob_reads where id = 3");

        expect($value)->toBeNull();
    })->with(['text_value', 'to_nclob(text_value)', 'binary_value']);

    it('should not be able to read a closed lob', function (string $read): void {
        $lob = $this->value(session(), 'select binary_value from lob_reads where id = 1');
        assert($lob instanceof Locator);
        $lob->close();

        expect(fn (): mixed => $lob->$read())->toThrow(UsageException::class, 'The Lob is closed.');
    })->with(['type', 'size', 'readChunk']);

    it('should be able to close a lob twice', function (): void {
        $lob = $this->value(session(), 'select binary_value from lob_reads where id = 1');
        assert($lob instanceof Locator);
        $lob->close();

        expect(function () use ($lob): void {
            $lob->close();
        })->not->toThrow(Throwable::class);
    });
});

describe('lobs from blocks and dml', function (): void {
    it('should be able to bring back driver lobs from the out binds of a block', function (): void {
        $execution = session()->execute(
            "begin :c := to_clob('text'); :n := to_nclob(unistr('\\65e5\\672c')); :b := to_blob(hextoraw('0102')); :none := null; end;",
            ['c' => new Out\Clob(), 'n' => new Out\NClob(), 'b' => new Out\Blob(), 'none' => new Out\Clob()],
            $this->options(),
        );

        ['c' => [$text], 'n' => [$national], 'b' => [$binary], 'none' => [$none]] = $execution->outValues();
        assert($text instanceof Locator && $national instanceof Locator && $binary instanceof Locator);
        expect(read($text))->toBe('text')
            ->and(read($national))->toBe("\u{65e5}\u{672c}")
            ->and(read($binary))->toBe("\x01\x02")
            ->and($text->type())->toBe(Type::Clob)
            ->and($national->type())->toBe(Type::NClob)
            ->and($binary->type())->toBe(Type::Blob)
            ->and($none)->toBeNull();
    });

    it('should be able to bring back a driver lob from a returning into of a block', function (): void {
        $execution = session()->execute(
            'begin update lob_reads set label = label where id = 1 returning text_value into :t; end;',
            ['t' => new Out\Clob()],
            $this->options(autocommit: false),
        );

        [$text] = $execution->outValues()['t'];
        expect(read($text))->toBe('Hello, LOB! Ação 日本');
    });

    it('should be able to bring back one driver lob per row from a returning into of dml', function (): void {
        $execution = session()->execute(
            'update lob_reads set label = label where id in (1, 2, 3) returning id, text_value, binary_value into :id, :t, :b',
            ['id' => new Out\Number(), 't' => new Out\Clob(), 'b' => new Out\Blob()],
            $this->options(autocommit: false),
        );

        ['id' => $ids, 't' => [$smallText, $emptyText, $nullText], 'b' => [$smallBinary, $emptyBinary, $nullBinary]] = $execution->outValues();
        expect($ids)->toBe([1, 2, 3])
            ->and(read($smallText))->toBe('Hello, LOB! Ação 日本')
            ->and(read($smallBinary))->toBe("\xDE\xAD\xBE\xEF")
            ->and(read($emptyText))->toBeEmpty()
            ->and(read($emptyBinary))->toBeEmpty()
            ->and($nullText)->toBeNull()
            ->and($nullBinary)->toBeNull();
    });
});

describe('inline lobs', function (): void {
    it('should be able to bring lob columns as strings, empty and null', function (): void {
        $rows = $this->rows(session(), <<<'SQL'
            select id, text_value, binary_value, to_nclob(text_value) as national_value
              from lob_reads where id <= 3 order by id
            SQL, [], $this->options(values: new ValueMapping(lobs: LobMode::Inline)));

        expect($rows)->toBe([
            ['ID' => 1, 'TEXT_VALUE' => 'Hello, LOB! Ação 日本', 'BINARY_VALUE' => "\xde\xad\xbe\xef", 'NATIONAL_VALUE' => 'Hello, LOB! Ação 日本'],
            ['ID' => 2, 'TEXT_VALUE' => '', 'BINARY_VALUE' => '', 'NATIONAL_VALUE' => ''],
            ['ID' => 3, 'TEXT_VALUE' => null, 'BINARY_VALUE' => null, 'NATIONAL_VALUE' => null],
        ]);
    });

    it('should be able to bring lob out binds as strings, empty and null', function (): void {
        $execution = session()->execute(
            "begin :c := to_clob('text'); :n := to_nclob(unistr('\\65e5\\672c')); :b := to_blob(hextoraw('0102'));
                   :e := empty_clob(); :none := null; end;",
            ['c' => new Out\Clob(), 'n' => new Out\NClob(), 'b' => new Out\Blob(), 'e' => new Out\Clob(), 'none' => new Out\Blob()],
            $this->options(values: new ValueMapping(lobs: LobMode::Inline)),
        );

        expect($execution->outValues())->toBe(['c' => ['text'], 'n' => ["\u{65e5}\u{672c}"], 'b' => ["\x01\x02"], 'e' => [''], 'none' => [null]]);
    });

    it('should be able to read multibyte text and surrogate pairs whole', function (): void {
        $rows = $this->rows(
            session(),
            "select to_clob(unistr('A\\00e7\\00e3o \\65e5\\672c \\D83D\\DE00\\D83D\\DE00 ') || level) as text_value, to_blob(hextoraw('dead' || to_char(level, 'fm0x'))) as binary_value from dual connect by level <= 3",
            [],
            $this->options(values: new ValueMapping(lobs: LobMode::Inline)),
        );

        expect($rows)->toBe([
            ['TEXT_VALUE' => "Ação 日本 \u{1f600}\u{1f600} 1", 'BINARY_VALUE' => "\xde\xad\x01"],
            ['TEXT_VALUE' => "Ação 日本 \u{1f600}\u{1f600} 2", 'BINARY_VALUE' => "\xde\xad\x02"],
            ['TEXT_VALUE' => "Ação 日本 \u{1f600}\u{1f600} 3", 'BINARY_VALUE' => "\xde\xad\x03"],
        ]);
    });

    it('should be able to read whole on either side of the prefetch size', function (int $characters): void {
        $rows = $this->rows(
            session(),
            "select rpad(to_clob('x'), $characters, 'x') as text_value from dual",
            [],
            $this->options(values: new ValueMapping(lobs: LobMode::Inline)),
        );

        expect($rows)->toBe([['TEXT_VALUE' => str_repeat('x', $characters)]]);
    })->with([32_767, 32_768]);

    it('should be able to read a 16 mib clob whole', function (): void {
        [['TEXT_VALUE' => $text]] = $this->rows(
            session(),
            'select text_value from lob_reads where id = 4',
            [],
            $this->options(values: new ValueMapping(lobs: LobMode::Inline)),
        );

        assert(\is_string($text));
        expect(md5($text))->toBe(md5(largeText()));
    });

    it('should be able to read a 16 mib blob whole', function (): void {
        [['BINARY_VALUE' => $binary]] = $this->rows(
            session(),
            'select binary_value from lob_reads where id = 4',
            [],
            $this->options(values: new ValueMapping(lobs: LobMode::Inline)),
        );

        assert(\is_string($binary));
        expect(md5($binary))->toBe(md5(largeBinary()));
    });
});

describe('lobs in cursors', function (): void {
    it('should be able to read the lob columns of a ref cursor', function (LobMode $lobs): void {
        $execution = session()->execute(
            'begin open :o for select id, text_value, to_nclob(text_value) as national_value, binary_value from lob_reads where id <= 4 order by id; end;',
            ['o' => new Out\RefCursor()],
            $this->options(values: new ValueMapping(lobs: $lobs)),
        );
        [$cursor] = $execution->outValues()['o'];
        assert($cursor instanceof Cursor);

        $rows = $cursor->fetchBatch();

        expect(array_column($cursor->columns(), 'type'))->toBe(['number', 'clob', 'nClob', 'blob'])
            ->and(comparable($rows))->toBe([
                ['ID' => 1, 'TEXT_VALUE' => 'Hello, LOB! Ação 日本', 'NATIONAL_VALUE' => 'Hello, LOB! Ação 日本', 'BINARY_VALUE' => "\xde\xad\xbe\xef"],
                ['ID' => 2, 'TEXT_VALUE' => '', 'NATIONAL_VALUE' => '', 'BINARY_VALUE' => ''],
                ['ID' => 3, 'TEXT_VALUE' => null, 'NATIONAL_VALUE' => null, 'BINARY_VALUE' => null],
                ['ID' => 4, 'TEXT_VALUE' => md5(largeText()), 'NATIONAL_VALUE' => md5(largeText()), 'BINARY_VALUE' => md5(largeBinary())],
            ]);
    });

    it('should be able to read the lob columns of a nested cursor', function (LobMode $lobs): void {
        $parent = session()->execute(
            'select cursor(select id, text_value, to_nclob(text_value) as national_value, binary_value from lob_reads where id <= 4 order by id) as nested_rows from dual',
            [],
            $this->options(values: new ValueMapping(lobs: $lobs)),
        )->cursor();
        assert($parent instanceof Cursor);
        [['NESTED_ROWS' => $cursor]] = $parent->fetchBatch();
        assert($cursor instanceof Cursor);

        $rows = $cursor->fetchBatch();

        expect(array_column($cursor->columns(), 'type'))->toBe(['number', 'clob', 'nClob', 'blob'])
            ->and(comparable($rows))->toBe([
                ['ID' => 1, 'TEXT_VALUE' => 'Hello, LOB! Ação 日本', 'NATIONAL_VALUE' => 'Hello, LOB! Ação 日本', 'BINARY_VALUE' => "\xde\xad\xbe\xef"],
                ['ID' => 2, 'TEXT_VALUE' => '', 'NATIONAL_VALUE' => '', 'BINARY_VALUE' => ''],
                ['ID' => 3, 'TEXT_VALUE' => null, 'NATIONAL_VALUE' => null, 'BINARY_VALUE' => null],
                ['ID' => 4, 'TEXT_VALUE' => md5(largeText()), 'NATIONAL_VALUE' => md5(largeText()), 'BINARY_VALUE' => md5(largeBinary())],
            ]);
    });

    it('should be able to read the lob columns of an implicit result', function (LobMode $lobs): void {
        $execution = session()->execute(
            'declare c sys_refcursor; begin open c for select id, text_value, to_nclob(text_value) as national_value, binary_value from lob_reads where id <= 4 order by id; dbms_sql.return_result(c); end;',
            [],
            $this->options(values: new ValueMapping(lobs: $lobs)),
        );
        [$cursor] = $execution->implicitResults();

        $rows = $cursor->fetchBatch();

        expect(array_column($cursor->columns(), 'type'))->toBe(['number', 'clob', 'nClob', 'blob'])
            ->and(comparable($rows))->toBe([
                ['ID' => 1, 'TEXT_VALUE' => 'Hello, LOB! Ação 日本', 'NATIONAL_VALUE' => 'Hello, LOB! Ação 日本', 'BINARY_VALUE' => "\xde\xad\xbe\xef"],
                ['ID' => 2, 'TEXT_VALUE' => '', 'NATIONAL_VALUE' => '', 'BINARY_VALUE' => ''],
                ['ID' => 3, 'TEXT_VALUE' => null, 'NATIONAL_VALUE' => null, 'BINARY_VALUE' => null],
                ['ID' => 4, 'TEXT_VALUE' => md5(largeText()), 'NATIONAL_VALUE' => md5(largeText()), 'BINARY_VALUE' => md5(largeBinary())],
            ]);
    });
})->with(LobMode::cases());

/**
 * The rows with each LOB read to its contents, and contents longer than
 * 1 KiB replaced by their MD5, so that rows compare readably.
 *
 * @param list<array<int|string, mixed>> $rows
 *
 * @return list<array<int|string, mixed>>
 */
function comparable(array $rows): array
{
    return array_map(static fn (array $row): array => array_map(static function (mixed $value): mixed {
        $value = $value instanceof Locator ? read($value) : $value;

        return \is_string($value) && \strlen($value) > 1024 ? md5($value) : $value;
    }, $row), $rows);
}

function read(mixed $lob): string
{
    assert($lob instanceof Locator);
    $contents = '';
    while (($chunk = $lob->readChunk()) !== '') {
        $contents .= $chunk;
    }

    return $contents;
}

/**
 * lob_reads row 4's CLOB: 262,144 lines of 64 characters; line n is the
 * 8-digit n, a space, `ação café 日本`, a space, 41 `x` and LF (71 bytes).
 */
function largeText(): string
{
    $tail = " a\u{e7}\u{e3}o caf\u{e9} \u{65e5}\u{672c} " . str_repeat('x', 41) . "\n";
    $text = '';
    for ($line = 1; $line <= 262_144; ++$line) {
        $text .= \sprintf('%08d', $line) . $tail;
    }

    return $text;
}

/**
 * lob_reads row 4's BLOB: the byte at offset k is k mod 256.
 */
function largeBinary(): string
{
    return str_repeat(implode('', array_map(\chr(...), range(0, 255))), 65_536);
}
