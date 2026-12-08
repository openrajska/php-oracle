--TEST--
should be able to read a chunk it refused once memory allows
--SKIPIF--
<?php require __DIR__ . '/skipif.inc'; ?>
--INI--
memory_limit=16M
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
use Rajska\Oracle\Database\Extension\Exception;

require __DIR__ . '/connect.inc';

$connection = connection();
// Two chunks of each: 1 Mi `a` then 1 Mi `b`, and 1 MiB of 0x01 then 1 MiB
// of 0x02.
$lobs = $connection->execute(<<<'SQL'
    declare
        l_text clob;
        l_binary blob;
    begin
        dbms_lob.createtemporary(l_text, true);
        dbms_lob.createtemporary(l_binary, true);
        for i in 1 .. 64 loop
            dbms_lob.writeappend(l_text, 16384, rpad('a', 16384, 'a'));
            dbms_lob.writeappend(l_binary, 16384, utl_raw.copies(hextoraw('01'), 16384));
        end loop;
        for i in 1 .. 64 loop
            dbms_lob.writeappend(l_text, 16384, rpad('b', 16384, 'b'));
            dbms_lob.writeappend(l_binary, 16384, utl_raw.copies(hextoraw('02'), 16384));
        end loop;
        :text := l_text;
        :binary := l_binary;
    end;
    SQL, ['text' => new Out\Clob(), 'binary' => new Out\Blob()], options())['outValues'];

foreach (['text' => 'a', 'binary' => "\x01"] as $name => $first) {
    $lob = $lobs[$name][0];
    $ballast = str_repeat('x', ini_parse_quantity(ini_get('memory_limit')) - memory_get_usage(true) - 512 * 1024);
    try {
        $lob->readChunk();
    } catch (Exception $e) {
    }
    unset($ballast);

    echo $name, ': ', $lob->readChunk() === str_repeat($first, 1 << 20) ? 'the refused chunk' : 'another chunk', PHP_EOL;
}
?>
--EXPECT--
text: the refused chunk
binary: the refused chunk
