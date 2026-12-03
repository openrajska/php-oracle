--TEST--
keeps surrogate pairs whole at every chunk boundary of a read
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

final class NClob implements \Rajska\Oracle\Database\Binds\Bindable
{
}

namespace Test;

use Rajska\Oracle\Database\Binds\Out;

require __DIR__ . '/connect.inc';

$connection = connection();
// 560,000 surrogate pairs after the prefix: the first chunk of 1 Mi code
// units ends inside a pair after 'a', and between two pairs after 'ab'.
$prefixes = ['a chunk end inside a pair' => 'a', 'a chunk end between two pairs' => 'ab'];

foreach (['clob' => new Out\Clob(), 'nclob' => new Out\NClob()] as $type => $bind) {
    foreach ($prefixes as $where => $prefix) {
        $lob = $connection->execute(
            "declare
                l $type;
                g varchar2(32767);
            begin
                dbms_lob.createtemporary(l, true);
                dbms_lob.append(l, to_$type(:prefix));
                for i in 1 .. 4000 loop g := g || unistr('\\D83D\\DE00'); end loop;
                for i in 1 .. 140 loop dbms_lob.append(l, to_$type(g)); end loop;
                :l := l;
            end;",
            ['prefix' => $prefix, 'l' => $bind],
            options(),
        )['outValues']['l'][0];

        $contents = '';
        while (($chunk = $lob->readChunk()) !== '') {
            $contents .= $chunk;
        }

        echo $type, ', ', $where, ': size ', $lob->size(), ', ';
        echo $contents === $prefix . str_repeat("\u{1f600}", 560_000) ? 'exact' : 'different', PHP_EOL;
    }
}
?>
--EXPECT--
clob, a chunk end inside a pair: size 1120001, exact
clob, a chunk end between two pairs: size 1120002, exact
nclob, a chunk end inside a pair: size 1120001, exact
nclob, a chunk end between two pairs: size 1120002, exact
