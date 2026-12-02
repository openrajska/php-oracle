--TEST--
costs no fetch round trip of its own for the lob columns of a cursor under lob mode locator
--SKIPIF--
<?php require __DIR__ . '/skipif.inc'; ?>
--FILE--
<?php

namespace Rajska\Oracle\Database\Binds;

interface Bindable
{
}

namespace Rajska\Oracle\Database\Binds\Out;

final class RefCursor implements \Rajska\Oracle\Database\Binds\Bindable
{
}

namespace Test;

use Rajska\Oracle\Database\Binds\Out\RefCursor;
use Rajska\Oracle\Database\Extension\Connection;

require __DIR__ . '/connect.inc';

// The parent of a nested cursor stays open while its cursor is read.
$kinds = [
    'a ref cursor' => fn (Connection $c, string $query) => [$c->execute("begin open :o for $query; end;", ['o' => new RefCursor()], options())['outValues']['o'][0], null],
    'a nested cursor' => function (Connection $c, string $query): array {
        $parent = $c->execute("select cursor($query) as nested_rows from dual", [], options())['cursor'];

        return [$parent->fetchBatch()[0]['NESTED_ROWS'], $parent];
    },
    'an implicit result' => fn (Connection $c, string $query) => [$c->execute("declare c sys_refcursor; begin open c for $query; dbms_sql.return_result(c); end;", [], options())['implicitResults'][0], null],
];
$connection = connection(['standalone' => true]);
$connection->execute('create table locator_lobs (id number(10), text_value clob, binary_value blob)', [], options());
$connection->execute("insert into locator_lobs values (1, unistr('Hello, LOB! A\\00e7\\00e3o \\65e5\\672c'), hextoraw('DEADBEEF'))", [], options());
$connection->execute('insert into locator_lobs values (2, empty_clob(), empty_blob())', [], options());
$connection->execute('insert into locator_lobs values (3, null, null)', [], options());
$connection->execute(<<<'SQL'
    declare
        l_text clob;
        l_binary blob;
    begin
        insert into locator_lobs values (4, empty_clob(), empty_blob()) returning text_value, binary_value into l_text, l_binary;
        for i in 1 .. 256 loop
            dbms_lob.writeappend(l_text, 4096, rpad('x', 4096, 'x'));
            dbms_lob.writeappend(l_binary, 4096, hextoraw(rpad('ab', 8192, 'ab')));
        end loop;
    end;
    SQL, [], options());
$sid = sid($connection);

foreach ($kinds as $kind => $open) {
    $fetch = function (string $query) use ($open, $connection, $sid): int {
        [$cursor, $parent] = $open($connection, $query);

        return roundTrips($sid, function () use ($cursor): void {
            while ($cursor->fetchBatch() !== []) {
            }
        });
    };

    $withLobs = $fetch('select id, text_value, to_nclob(text_value) as national_value, binary_value from locator_lobs order by id');
    $withoutLobs = $fetch('select id from locator_lobs order by id');

    echo $kind, ': ', $withLobs - $withoutLobs, PHP_EOL;
}
?>
--CLEAN--
<?php
require __DIR__ . '/connect.inc';

connection(['standalone' => true])->execute('drop table if exists locator_lobs purge', [], options());
?>
--EXPECT--
a ref cursor: 0
a nested cursor: 0
an implicit result: 0
