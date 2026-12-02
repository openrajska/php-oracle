--TEST--
should be able to read a 16 MiB LOB back exactly at one round trip per chunk
--SKIPIF--
<?php require __DIR__ . '/skipif.inc'; ?>
--FILE--
<?php

namespace Rajska\Oracle\Database\Binds;

interface Bindable
{
}

namespace Rajska\Oracle\Database\Binds\Out;

final class Clob implements \Rajska\Oracle\Database\Binds\Bindable
{
}

final class Blob implements \Rajska\Oracle\Database\Binds\Bindable
{
}

namespace Test;

use Rajska\Oracle\Database\Binds\Out;

require __DIR__ . '/connect.inc';

// 262,144 lines of 64 characters: the 8-digit line number, a space,
// `ação café 日本`, a space, 41 `x` and LF.
$tail = " a\u{e7}\u{e3}o caf\u{e9} \u{65e5}\u{672c} " . str_repeat('x', 41) . "\n";
$text = '';
for ($line = 1; $line <= 262_144; ++$line) {
    $text .= sprintf('%08d', $line) . $tail;
}
// The byte at offset k is k mod 256.
$binary = str_repeat(implode('', array_map(chr(...), range(0, 255))), 65_536);

$connection = connection();
$sid = sid($connection);
$lobs = $connection->execute(<<<'SQL'
    declare
        l_text clob;
        l_binary blob;
        l_buffer varchar2(32767);
        l_hex varchar2(32767);
    begin
        dbms_lob.createtemporary(l_text, true);
        dbms_lob.createtemporary(l_binary, true);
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
        :text := l_text;
        :binary := l_binary;
    end;
    SQL, ['text' => new Out\Clob(), 'binary' => new Out\Blob()], options())['outValues'];

foreach (['text' => $text, 'binary' => $binary] as $name => $expected) {
    $lob = $lobs[$name][0];
    $contents = '';
    $trips = [];
    do {
        $chunk = '';
        $trips[] = roundTrips($sid, function () use ($lob, &$chunk): void {
            $chunk = $lob->readChunk();
        });
        $contents .= $chunk;
    } while ($chunk !== '');

    echo $name, ': size ', $lob->size(), ', ', count($trips), ' reads of at most ', max($trips), ' round trip, ';
    echo $contents === $expected ? 'exact' : 'different', PHP_EOL;
}
?>
--EXPECT--
text: size 16777216, 17 reads of at most 1 round trip, exact
binary: size 16777216, 17 reads of at most 1 round trip, exact
