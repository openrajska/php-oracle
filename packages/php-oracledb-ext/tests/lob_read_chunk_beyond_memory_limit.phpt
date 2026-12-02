--TEST--
should not be able to read a chunk memory_limit cannot hold, and reads on once memory allows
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
// Two chunks of each: 2 MiB of `x`, and 2 MiB of 0xff.
$lobs = $connection->execute(<<<'SQL'
    declare
        l_text clob;
        l_binary blob;
    begin
        dbms_lob.createtemporary(l_text, true);
        dbms_lob.createtemporary(l_binary, true);
        for i in 1 .. 128 loop
            dbms_lob.writeappend(l_text, 16384, rpad('x', 16384, 'x'));
            dbms_lob.writeappend(l_binary, 16384, utl_raw.copies(hextoraw('ff'), 16384));
        end loop;
        :text := l_text;
        :binary := l_binary;
    end;
    SQL, ['text' => new Out\Clob(), 'binary' => new Out\Blob()], options())['outValues'];

foreach (['text', 'binary'] as $name) {
    $lob = $lobs[$name][0];
    $ballast = str_repeat('x', ini_parse_quantity(ini_get('memory_limit')) - memory_get_usage(true) - 512 * 1024);
    try {
        $lob->readChunk();
        echo $name, ': read', PHP_EOL;
    } catch (Exception $e) {
        echo $name, ': ', $e->kind, ': ', $e->getMessage(), PHP_EOL;
    }
    unset($ballast);

    echo $name, ': ', strlen($lob->readChunk()), ' bytes', PHP_EOL;
}
?>
--EXPECTF--
text: unsupported: The Lob's next chunk does not fit in memory_limit, which leaves %d bytes; raise memory_limit to read it.
text: 1048576 bytes
binary: unsupported: The Lob's next chunk does not fit in memory_limit, which leaves %d bytes; raise memory_limit to read it.
binary: 1048576 bytes
