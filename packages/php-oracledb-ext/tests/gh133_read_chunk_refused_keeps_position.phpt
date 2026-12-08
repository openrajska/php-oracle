--TEST--
should be able to read again the chunk memory_limit refused, from a CLOB or an NCLOB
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

final class NClob implements \Rajska\Oracle\Database\Binds\Bindable
{
}

namespace Test;

use Rajska\Oracle\Database\Binds\Out;
use Rajska\Oracle\Database\Extension\Exception;

require __DIR__ . '/connect.inc';

$connection = connection();

foreach (['clob' => new Out\Clob(), 'nclob' => new Out\NClob()] as $type => $bind) {
    // Two chunks: 1 Mi `a`, then 1 Mi `b`.
    $lob = $connection->execute(
        "declare
            l $type;
        begin
            dbms_lob.createtemporary(l, true);
            for i in 1 .. 64 loop dbms_lob.append(l, to_$type(rpad('a', 16384, 'a'))); end loop;
            for i in 1 .. 64 loop dbms_lob.append(l, to_$type(rpad('b', 16384, 'b'))); end loop;
            :l := l;
        end;",
        ['l' => $bind],
        options(),
    )['outValues']['l'][0];
    $ballast = str_repeat('x', ini_parse_quantity(ini_get('memory_limit')) - memory_get_usage(true) - 512 * 1024);
    try {
        $lob->readChunk();
    } catch (Exception $e) {
    }
    unset($ballast);

    echo $type, ': ', $lob->readChunk() === str_repeat('a', 1 << 20) ? 'the refused chunk' : 'another chunk', PHP_EOL;
}
?>
--EXPECT--
clob: the refused chunk
nclob: the refused chunk
