<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Tests\Driver\Lob\LobBindTest;

use Override;
use Rajska\Oracle\Database\Binds\In;
use Rajska\Oracle\Database\Binds\InOut;
use Rajska\Oracle\Database\Binds\Out;
use Rajska\Oracle\Database\Contracts\Driver\Cursor;
use Rajska\Oracle\Database\Contracts\Driver\Locator;
use Rajska\Oracle\Database\Contracts\Driver\Response;
use Rajska\Oracle\Database\Exceptions\UsageException;
use Rajska\Oracle\Database\Tests\Driver\TestCase;
use Stringable;

uses(TestCase::class);

beforeEach(function (): void {
    schema()->run(<<<'SQL'
        create table lob_binds (
            id number(10) primary key,
            label varchar2(50) not null,
            text_value clob,
            binary_value blob
        )
        SQL);
    schema()->run("insert into lob_binds values (1, 'small', 'small', hextoraw('DEADBEEF'))");
    schema()->run("insert into lob_binds values (2, 'empty', empty_clob(), empty_blob())");
    schema()->run(<<<'SQL'
        declare
            l_text clob;
            l_binary blob;
            l_buffer varchar2(32767);
            l_hex varchar2(32767);
        begin
            insert into lob_binds values (4, 'large', empty_clob(), empty_blob())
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

describe('lob binds', function (): void {
    it('should be able to bind each lob class in, out and in out through its plsql type', function (string $plsql, array $binds, array $contents): void {
        /** @var array<string, mixed> $binds */
        $execution = session()->execute(
            "declare
                   procedure p(i in $plsql, o out $plsql, io in out $plsql) is
                   begin
                     o := i;
                     io := io;
                   end;
                 begin
                   p(:i, :o, :io);
                   :i_null := case when :i is null then 1 else 0 end;
                 end;",
            [...$binds, 'i_null' => new Out\Number()],
            $this->options(),
        );

        ['o' => [$out], 'io' => [$inOut], 'i_null' => $inIsNull] = $execution->outValues();
        expect([read($out), read($inOut)])->toBe($contents)
            ->and($inIsNull)->toBe([0]);
    })->with([
        ['clob', ['i' => new In\Clob("h\u{e9}llo \u{65e5}\u{672c} \u{1f600}"), 'o' => new Out\Clob(), 'io' => new InOut\Clob('ab')], ["h\u{e9}llo \u{65e5}\u{672c} \u{1f600}", 'ab']],
        ['nclob', ['i' => new In\NClob("h\u{e9}llo \u{65e5}\u{672c} \u{1f600}"), 'o' => new Out\NClob(), 'io' => new InOut\NClob('é日')], ["h\u{e9}llo \u{65e5}\u{672c} \u{1f600}", 'é日']],
        ['blob', ['i' => new In\Blob("\x00\xff\x80"), 'o' => new Out\Blob(), 'io' => new InOut\Blob("\x01\x02")], ["\x00\xff\x80", "\x01\x02"]],
        ['clob', ['i' => new In\Clob(stream("h\u{e9}llo \u{65e5}\u{672c} \u{1f600}")), 'o' => new Out\Clob(), 'io' => new InOut\Clob(stream('ab'))], ["h\u{e9}llo \u{65e5}\u{672c} \u{1f600}", 'ab']],
        ['blob', ['i' => new In\Blob(stream("\x00\xff\x80")), 'o' => new Out\Blob(), 'io' => new InOut\Blob(stream("\x01\x02"))], ["\x00\xff\x80", "\x01\x02"]],
        ['clob', ['i' => new In\Clob(''), 'o' => new Out\Clob(), 'io' => new InOut\Clob('kept')], ['', 'kept']],
        ['blob', ['i' => new In\Blob(''), 'o' => new Out\Blob(), 'io' => new InOut\Blob("\xff")], ['', "\xff"]],
    ]);

    it('should be able to bind null for each lob class', function (string $plsql, array $binds): void {
        /** @var array<string, mixed> $binds */
        $execution = session()->execute(
            "declare
                   procedure p(i in $plsql, o out $plsql, io in out $plsql) is
                   begin
                     o := i;
                   end;
                 begin
                   p(:i, :o, :io);
                 end;",
            $binds,
            $this->options(),
        );

        expect($execution->outValues())->toBe(['o' => [null], 'io' => [null]]);
    })->with([
        ['clob', ['i' => new In\Clob(null), 'o' => new Out\Clob(), 'io' => new InOut\Clob(null)]],
        ['nclob', ['i' => new In\NClob(null), 'o' => new Out\NClob(), 'io' => new InOut\NClob(null)]],
        ['blob', ['i' => new In\Blob(null), 'o' => new Out\Blob(), 'io' => new InOut\Blob(null)]],
    ]);

    it('should be able to round trip a large in out lob', function (): void {
        $text = str_repeat("caf\u{e9} \u{65e5}\u{672c} ", 80_000);
        $binary = random_bytes((1 << 20) + 7);

        $execution = session()->execute(
            "begin :changed := :changed || 'end'; :bytes := :bytes; end;",
            ['changed' => new InOut\Clob($text), 'bytes' => new InOut\Blob(stream($binary))],
            $this->options(),
        );

        ['changed' => [$changed], 'bytes' => [$bytes]] = $execution->outValues();
        expect(md5(read($changed)))->toBe(md5($text . 'end'))
            ->and(md5(read($bytes)))->toBe(md5($binary));
    });

    it('should be able to read a lob given back from a lob bind while it is held', function (): void {
        $connection = session();
        [$out] = $connection->execute('begin :o := :i; end;', ['i' => new In\Clob('kept'), 'o' => new Out\Clob()], $this->options())->outValues()['o'];
        $cursor = $connection->execute('select :b as b from dual', ['b' => new In\Blob("\x01\x02")], $this->options())->cursor();
        assert($cursor instanceof Cursor);
        [$row] = $cursor->fetchBatch();

        $connection->execute('begin :n := 1; end;', ['n' => new Out\Number()], $this->options());
        $this->value($connection, 'select 1 from dual');

        expect(read($out))->toBe('kept')
            ->and(read($row['B'] ?? null))->toBe("\x01\x02");
    });
});

describe('large lobs', function (): void {
    it('should be able to write a 16 mib lob exactly through sql from strings', function (): void {
        $connection = session();

        $connection->execute(
            "insert into lob_binds (id, label, text_value, binary_value) values (100, 'written', :t, :b)",
            ['t' => new In\Clob(largeText()), 'b' => new In\Blob(largeBinary())],
            $this->options(autocommit: false),
        );

        expect($this->rows($connection, <<<'SQL'
            select dbms_lob.compare(w.text_value, r.text_value) as t,
                   dbms_lob.compare(w.binary_value, r.binary_value) as b
              from lob_binds w, lob_binds r
             where w.id = 100 and r.id = 4
            SQL, [], $this->options(autocommit: false)))->toBe([['T' => 0, 'B' => 0]]);
    });

    it('should be able to write a 16 mib lob exactly through sql from streams', function (): void {
        $connection = session();

        $connection->execute(
            "insert into lob_binds (id, label, text_value, binary_value) values (100, 'written', :t, :b)",
            ['t' => new In\Clob(stream(largeText())), 'b' => new In\Blob(stream(largeBinary()))],
            $this->options(autocommit: false),
        );

        expect($this->rows($connection, <<<'SQL'
            select dbms_lob.compare(w.text_value, r.text_value) as t,
                   dbms_lob.compare(w.binary_value, r.binary_value) as b
              from lob_binds w, lob_binds r
             where w.id = 100 and r.id = 4
            SQL, [], $this->options(autocommit: false)))->toBe([['T' => 0, 'B' => 0]]);
    });

    it('should be able to bring a 16 mib lob exactly into plsql from strings', function (): void {
        $execution = session()->execute(
            <<<'SQL'
                declare
                  l_row lob_binds%rowtype;
                begin
                  select * into l_row from lob_binds where id = 4;
                  :t := dbms_lob.compare(:text, l_row.text_value);
                  :n := dbms_lob.compare(:national, to_nclob(l_row.text_value));
                  :b := dbms_lob.compare(:binary, l_row.binary_value);
                  :t_length := dbms_lob.getlength(:text);
                end;
                SQL,
            [
                'text' => new In\Clob(largeText()), 'national' => new In\NClob(largeText()), 'binary' => new In\Blob(largeBinary()),
                't' => new Out\Number(), 'n' => new Out\Number(), 'b' => new Out\Number(), 't_length' => new Out\Number(),
            ],
            $this->options(),
        );

        expect($execution->outValues())->toBe(['t' => [0], 'n' => [0], 'b' => [0], 't_length' => [16 * 1024 * 1024]]);
    });

    it('should be able to bring a 16 mib lob exactly into plsql from streams', function (): void {
        $execution = session()->execute(
            <<<'SQL'
                declare
                  l_row lob_binds%rowtype;
                begin
                  select * into l_row from lob_binds where id = 4;
                  :t := dbms_lob.compare(:text, l_row.text_value);
                  :n := dbms_lob.compare(:national, to_nclob(l_row.text_value));
                  :b := dbms_lob.compare(:binary, l_row.binary_value);
                  :t_length := dbms_lob.getlength(:text);
                end;
                SQL,
            [
                'text' => new In\Clob(stream(largeText())), 'national' => new In\NClob(stream(largeText())), 'binary' => new In\Blob(stream(largeBinary())),
                't' => new Out\Number(), 'n' => new Out\Number(), 'b' => new Out\Number(), 't_length' => new Out\Number(),
            ],
            $this->options(),
        );

        expect($execution->outValues())->toBe(['t' => [0], 'n' => [0], 'b' => [0], 't_length' => [16 * 1024 * 1024]]);
    });
});

describe('streams', function (): void {
    it('should be able to bind a stream from its position to its end', function (): void {
        $stream = stream('skip:kept');
        fseek($stream, 5);

        $execution = session()->execute('begin :o := :i; end;', ['i' => new In\Clob($stream), 'o' => new Out\Clob()], $this->options());

        [$out] = $execution->outValues()['o'];
        expect(read($out))->toBe('kept')
            ->and(feof($stream))->toBeTrue();
    });

    it('should be able to bind an empty stream as an empty lob', function (): void {
        $execution = session()->execute('begin :length := dbms_lob.getlength(:e); end;', ['e' => new In\Blob(stream('')), 'length' => new Out\Number()], $this->options());

        expect($execution->outValues())->toBe(['length' => [0]]);
    });
});

describe('invalid values', function (): void {
    it('should not be able to bind text that is not utf8', function (In\Clob | In\NClob $bind, string $message): void {
        $connection = session();

        expect(fn (): Response => $connection->execute('begin :v := :v; end;', ['v' => $bind], $this->options()))
            ->toThrow(function (UsageException $thrown) use ($message): void {
                expect($thrown->getMessage())->toBe($message);
            })
            ->and($this->value($connection, 'select 1 from dual'))->toBe(1);
    })->with([
        [new In\Clob("ok \xff"), "Bind 'v': the string is not valid UTF-8; bind binary data with In\\Raw or In\\Blob."],
        [new In\NClob(stream(str_repeat('a', 10) . "\xff")), "Bind 'v': the stream is not valid UTF-8 at byte 10; bind binary data with In\\Blob."],
        'a stream ending inside a character' => [new In\Clob(stream("ends inside \xe6\x97")), "Bind 'v': the stream is not valid UTF-8 at byte 12; bind binary data with In\\Blob."],
    ]);

    it('should not be able to build a lob bind from a value that is neither a string nor a stream', function (string $class, mixed $value, string $message): void {
        expect(fn (): object => new $class($value))->toThrow(UsageException::class, $message);
    })->with([
        [In\Clob::class, 5, 'A LOB bind takes a string, an open stream resource or null, but was given int.'],
        [InOut\NClob::class, [], 'A LOB bind takes a string, an open stream resource or null, but was given array.'],
        'a Stringable' => [In\Clob::class, new class implements Stringable {
            #[Override]
            public function __toString(): string
            {
                return 'x';
            }
        }, 'A LOB bind takes a string, an open stream resource or null, but was given Stringable@anonymous.'],
    ]);

    it('should not be able to build a lob bind from a closed stream', function (): void {
        $stream = stream('x');
        fclose($stream);

        expect(fn (): In\Blob => new In\Blob($stream))
            ->toThrow(UsageException::class, 'A LOB bind takes a string, an open stream resource or null, but was given resource (closed).');
    });
});

describe('returning into', function (): void {
    it('should be able to bring back a lob written by sql', function (): void {
        $execution = session()->execute(
            'update lob_binds set text_value = :v, binary_value = :w where id = 1 returning text_value, binary_value into :t, :b',
            ['v' => new In\Clob(str_repeat('x', 100)), 'w' => new In\Blob("\x00\xFF"), 't' => new Out\Clob(), 'b' => new Out\Blob()],
            $this->options(autocommit: false),
        );

        ['t' => [$text], 'b' => [$binary]] = $execution->outValues();
        expect(read($text))->toBe(str_repeat('x', 100))
            ->and(read($binary))->toBe("\x00\xFF");
    });

    it('should be able to bring back the lobs written by array dml as one list per row', function (): void {
        $arrayDml = session()->executeMany('update lob_binds set text_value = :v, binary_value = :w where id = :id returning text_value, binary_value into :t, :b', [
            ['v' => new In\Clob('one'), 'w' => new In\Blob("\x01"), 'id' => 1, 't' => new Out\Clob(), 'b' => new Out\Blob()],
            ['v' => new In\Clob('two'), 'w' => new In\Blob("\x02"), 'id' => 2, 't' => new Out\Clob(), 'b' => new Out\Blob()],
        ], $this->options(autocommit: false));

        ['t' => [[$firstText], [$secondText]], 'b' => [[$firstBinary], [$secondBinary]]] = $arrayDml->outValues();
        expect([read($firstText), read($secondText)])->toBe(['one', 'two'])
            ->and([read($firstBinary), read($secondBinary)])->toBe(["\x01", "\x02"]);
    });
});

/**
 * @return resource
 */
function stream(string $contents)
{
    $stream = fopen('php://memory', 'w+b');
    assert(\is_resource($stream));
    fwrite($stream, $contents);
    rewind($stream);

    return $stream;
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
 * lob_binds row 4's CLOB: 262,144 lines of 64 characters; line n is the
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
 * lob_binds row 4's BLOB: the byte at offset k is k mod 256.
 */
function largeBinary(): string
{
    return str_repeat(implode('', array_map(\chr(...), range(0, 255))), 65_536);
}
