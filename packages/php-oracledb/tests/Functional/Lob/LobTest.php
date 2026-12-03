<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Tests\Functional\Lob\LobTest;

use Rajska\Oracle\Database\Binds\In;
use Rajska\Oracle\Database\Binds\InOut;
use Rajska\Oracle\Database\Binds\Out;
use Rajska\Oracle\Database\DataType\Type;
use Rajska\Oracle\Database\Exceptions\UsageException;
use Rajska\Oracle\Database\Lob\Lob;
use Rajska\Oracle\Database\Lob\Stream;
use Rajska\Oracle\Database\Statement\LobMode;
use Rajska\Oracle\Database\Statement\Options;
use Rajska\Oracle\Database\Statement\ValueMapping;
use Rajska\Oracle\Database\Tests\Functional\TestCase;

uses(TestCase::class);

beforeEach(function (): void {
    schema()->run('create table lobs (id number(10) primary key, label varchar2(50) not null, text_value clob, binary_value blob)');
    schema()->run("insert into lobs values (1, 'small', unistr('Hello, LOB! A\\00e7\\00e3o \\65e5\\672c'), hextoraw('DEADBEEF'))");
    schema()->run("insert into lobs values (2, 'empty', empty_clob(), empty_blob())");
    schema()->run("insert into lobs values (3, 'null', null, null)");
    schema()->run(<<<'SQL'
        declare
            l_text clob;
            l_binary blob;
            l_buffer varchar2(32767);
            l_hex varchar2(32767);
        begin
            insert into lobs values (4, 'large', empty_clob(), empty_blob())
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
    schema()->run(<<<'SQL'
        create function lob_length(p_text clob) return number is
        begin
            return dbms_lob.getlength(p_text);
        end;
        SQL);
    schema()->run(<<<'SQL'
        create function lob_clob(p_null boolean default false, p_empty boolean default false) return clob is
        begin
            if p_null then
                return null;
            end if;
            return case when p_empty then empty_clob() else to_clob(unistr('A\00e7\00e3o \65e5\672c')) end;
        end;
        SQL);
    schema()->run(<<<'SQL'
        create function lob_nclob(p_null boolean default false, p_empty boolean default false) return nclob is
        begin
            if p_null then
                return null;
            end if;
            return case when p_empty then to_nclob(empty_clob()) else to_nclob(unistr('A\00e7\00e3o \65e5\672c')) end;
        end;
        SQL);
    schema()->run(<<<'SQL'
        create function lob_blob(p_null boolean default false, p_empty boolean default false) return blob is
        begin
            if p_null then
                return null;
            end if;
            return case when p_empty then empty_blob() else to_blob(hextoraw('DEADBEEF')) end;
        end;
        SQL);
});

dataset('lob functions', [
    ['clob', 'lob_clob'],
    ['nClob', 'lob_nclob'],
    ['blob', 'lob_blob'],
]);

describe('reading lobs', function (): void {
    it('should be able to read a lob column as a lob of its type', function (): void {
        $row = connect()->select('select text_value, binary_value from lobs where id = 1')->first();

        assert($row !== null);
        $text = lob($row['TEXT_VALUE']);
        $binary = lob($row['BINARY_VALUE']);
        expect([$text->type(), $text->size(), $text->contents()])->toBe([Type::Clob, 19, 'Hello, LOB! Ação 日本'])
            ->and([$binary->type(), $binary->size(), $binary->contents()])->toBe([Type::Blob, 4, "\xde\xad\xbe\xef"]);
    });

    it('gives no contents once every byte was read', function (): void {
        $lob = lob(connect()->select('select text_value from lobs where id = 1')->value());
        $lob->contents();

        $rest = $lob->contents();

        expect($rest)->toBeEmpty();
    });

    it('gives an empty stream once every byte was read', function (): void {
        $lob = lob(connect()->select('select text_value from lobs where id = 1')->value());
        $lob->contents();

        $rest = stream_get_contents($lob->stream());

        expect($rest)->toBe('');
    });
});

describe('streaming', function (): void {
    it('should be able to stream a 16 mib clob exactly', function (): void {
        $stream = lob(connect()->select('select text_value from lobs where id = 4')->value())->stream();

        $contents = (string) stream_get_contents($stream);

        expect(md5($contents))->toBe(md5(largeText()))
            ->and(feof($stream))->toBeTrue();
    });

    it('should be able to stream a 16 mib blob exactly', function (): void {
        $stream = lob(connect()->select('select binary_value from lobs where id = 4')->value())->stream();

        $contents = (string) stream_get_contents($stream);

        expect(md5($contents))->toBe(md5(largeBinary()));
    });

    it('should not be able to open a lob stream without a lob', function (): void {
        $openedPath = null;
        $stream = new Stream();

        $opened = $stream->stream_open('rajska-lob://lob', 'rb', 0, $openedPath);

        expect($opened)->toBeFalse();
    });

    it('should not be able to open a lob stream for writing', function (): void {
        $openedPath = null;
        $stream = new Stream();
        $stream->context = stream_context_create(['rajska-lob' => ['read' => static fn (): string => '']]);

        $opened = $stream->stream_open('rajska-lob://lob', 'wb', 0, $openedPath);

        expect($opened)->toBeFalse();
    });
});

describe('out binds', function (): void {
    it('should be able to read each lob out bind as a lob', function (): void {
        $execution = connect()->run(
            "begin :c := to_clob('text'); :n := to_nclob(unistr('\\65e5\\672c')); :b := to_blob(hextoraw('0102')); :none := null; end;",
            ['c' => new Out\Clob(), 'n' => new Out\NClob(), 'b' => new Out\Blob(), 'none' => new Out\Clob()],
        );

        $national = $execution->out('n')->lob();

        assert($national instanceof Lob);
        expect($execution->out('c')->lob()?->contents())->toBe('text')
            ->and([$national->type(), $national->contents()])->toBe([Type::NClob, '日本'])
            ->and($execution->out('b')->lob()?->contents())->toBe("\x01\x02")
            ->and($execution->out('none')->lob())->toBeNull();
    });

    it('should not be able to read a lob out value as a string', function (): void {
        $execution = connect()->run("begin :c := to_clob('text'); end;", ['c' => new Out\Clob()]);

        expect(static fn (): string | null => $execution->out('c')->string())->toThrow(UsageException::class, 'not a string. Read it with lob().');
    });
});

describe('in binds', function (): void {
    it('should be able to write a stream into a clob', function (): void {
        $connection = connect();
        $file = tmpfile();
        assert($file !== false);
        fwrite($file, str_repeat("Ação 日本\n", 100_000));
        rewind($file);

        $connection->run("insert into lobs (id, label, text_value) values (100, 'written', :text)", ['text' => new In\Clob($file)]);

        expect(lob($connection->select('select text_value from lobs where id = 100')->value())->contents())->toBe(str_repeat("Ação 日本\n", 100_000));
    });

    it('should be able to write a string into a blob', function (): void {
        $connection = connect();

        $connection->run("insert into lobs (id, label, binary_value) values (100, 'written', :binary)", ['binary' => new In\Blob("\x00\xff")]);

        expect(lob($connection->select('select binary_value from lobs where id = 100')->value())->contents())->toBe("\x00\xff");
    });

    it('sends a supplemental character to an nclob as two code units', function (): void {
        $pending = connect()->function('lob_length', ['p_text' => new In\NClob('Ação 日本 😀')]);

        $length = $pending->number();

        expect($length)->toBe(10);
    });

    it('gives an in out clob back changed', function (): void {
        $execution = connect()->run("begin :c := :c || '!'; end;", ['c' => new InOut\Clob('Ação 日本')]);

        $lob = $execution->out('c')->lob();

        expect($lob?->contents())->toBe('Ação 日本!');
    });
});

describe('inline lobs', function (): void {
    it('should be able to read inline lob columns as strings', function (): void {
        $inline = new Options(values: new ValueMapping(lobs: LobMode::Inline));

        $rows = connect()->select('select text_value, binary_value from lobs where id <= 3 order by id', [], $inline)->all();

        expect($rows)->toBe([
            ['TEXT_VALUE' => 'Hello, LOB! Ação 日本', 'BINARY_VALUE' => "\xde\xad\xbe\xef"],
            ['TEXT_VALUE' => '', 'BINARY_VALUE' => ''],
            ['TEXT_VALUE' => null, 'BINARY_VALUE' => null],
        ]);
    });

    it('should be able to read an inline lob out value as a string', function (): void {
        $inline = new Options(values: new ValueMapping(lobs: LobMode::Inline));
        $execution = connect()->run("begin :c := to_clob('text'); end;", ['c' => new Out\Clob()], $inline);

        $value = $execution->out('c')->string();

        expect($value)->toBe('text');
    });

    it('should not be able to read an inline lob out value as a lob', function (): void {
        $inline = new Options(values: new ValueMapping(lobs: LobMode::Inline));
        $execution = connect()->run("begin :c := to_clob('text'); end;", ['c' => new Out\Clob()], $inline);

        expect(static fn (): Lob | null => $execution->out('c')->lob())
            ->toThrow(UsageException::class, 'Under ValueMapping(lobs: LobMode::Inline), a LOB arrives as a string: read it with string().');
    });
});

describe('function results', function (): void {
    it('should be able to read the clob a function returns', function (string $terminal, string $function, Type $type): void {
        $pending = connect()->function($function);

        $lob = lob($pending->$terminal());

        expect([$lob->type(), $lob->contents()])->toBe([$type, 'Ação 日本']);
    })->with([
        ['clob', 'lob_clob', Type::Clob],
        ['nClob', 'lob_nclob', Type::NClob],
    ]);

    it('should be able to read the blob a function returns', function (): void {
        $pending = connect()->function('lob_blob');

        $lob = lob($pending->blob());

        expect([$lob->type(), $lob->contents()])->toBe([Type::Blob, "\xde\xad\xbe\xef"]);
    });

    it('should be able to read an empty lob a function returns', function (string $terminal, string $function): void {
        $pending = connect()->function($function, ['p_empty' => true]);

        $lob = lob($pending->$terminal());

        expect($lob->size())->toBe(0);
    })->with('lob functions');

    it('gives null for a null lob a function returns', function (string $terminal, string $function): void {
        $pending = connect()->function($function, ['p_null' => true]);

        $value = $pending->$terminal();

        expect($value)->toBeNull();
    })->with('lob functions');

    it('should be able to read the lob a function returns as a string under the inline lob mode', function (string $terminal, string $function, string $contents): void {
        $pending = connect()->function($function, [], new Options(values: new ValueMapping(lobs: LobMode::Inline)));

        $value = $pending->$terminal();

        expect($value)->toBe($contents);
    })->with([
        ['clob', 'lob_clob', 'Ação 日本'],
        ['nClob', 'lob_nclob', 'Ação 日本'],
        ['blob', 'lob_blob', "\xde\xad\xbe\xef"],
    ]);

    it('gives an empty string for an empty lob a function returns under the inline lob mode', function (string $terminal, string $function): void {
        $pending = connect()->function($function, ['p_empty' => true], new Options(values: new ValueMapping(lobs: LobMode::Inline)));

        $value = $pending->$terminal();

        expect($value)->toBe('');
    })->with('lob functions');

    it('gives null for a null lob a function returns under the inline lob mode', function (string $terminal, string $function): void {
        $pending = connect()->function($function, ['p_null' => true], new Options(values: new ValueMapping(lobs: LobMode::Inline)));

        $value = $pending->$terminal();

        expect($value)->toBeNull();
    })->with('lob functions');
});

function lob(mixed $value): Lob
{
    assert($value instanceof Lob);

    return $value;
}

/**
 * Row 4's CLOB: 262,144 lines of 64 characters; line n is the 8-digit n, a
 * space, `ação café 日本`, a space, 41 `x` and LF (71 bytes).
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
 * Row 4's BLOB: the byte at offset k is k mod 256.
 */
function largeBinary(): string
{
    return str_repeat(implode('', array_map(\chr(...), range(0, 255))), 65_536);
}
