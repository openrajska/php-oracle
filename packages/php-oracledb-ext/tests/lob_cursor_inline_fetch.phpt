--TEST--
costs under lob mode inline in a cursor what it costs in a query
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
use Rajska\Oracle\Database\Extension\Cursor;

require __DIR__ . '/connect.inc';

function drain(Cursor $cursor): void
{
    while ($cursor->fetchBatch() !== []) {
    }
}

$query = 'select id, text_value, to_nclob(text_value) as national_value, binary_value from inline_cursor_lobs order by id';
// The parent of a nested cursor stays open while its cursor is read.
$kinds = [
    'a ref cursor' => fn (Connection $c, array $o) => [$c->execute("begin open :o for $query; end;", ['o' => new RefCursor()], $o)['outValues']['o'][0], null],
    'a nested cursor' => function (Connection $c, array $o) use ($query): array {
        $parent = $c->execute("select cursor($query) as nested_rows from dual", [], $o)['cursor'];

        return [$parent->fetchBatch()[0]['NESTED_ROWS'], $parent];
    },
    'an implicit result' => fn (Connection $c, array $o) => [$c->execute("declare c sys_refcursor; begin open c for $query; dbms_sql.return_result(c); end;", [], $o)['implicitResults'][0], null],
];
$connection = connection(['standalone' => true]);
$connection->execute('create table inline_cursor_lobs (id number(10), text_value clob, binary_value blob)', [], options());
$connection->execute("insert into inline_cursor_lobs values (1, unistr('Hello, LOB! A\\00e7\\00e3o \\65e5\\672c'), hextoraw('DEADBEEF'))", [], options());
$connection->execute('insert into inline_cursor_lobs values (2, empty_clob(), empty_blob())', [], options());
$connection->execute('insert into inline_cursor_lobs values (3, null, null)', [], options());
$connection->execute(<<<'SQL'
    declare
        l_text clob;
        l_binary blob;
    begin
        insert into inline_cursor_lobs values (4, empty_clob(), empty_blob()) returning text_value, binary_value into l_text, l_binary;
        for i in 1 .. 256 loop
            dbms_lob.writeappend(l_text, 4096, rpad('x', 4096, 'x'));
            dbms_lob.writeappend(l_binary, 4096, hextoraw(rpad('ab', 8192, 'ab')));
        end loop;
    end;
    SQL, [], options());
$sid = sid($connection);
$inline = ['lobs' => 'inline'] + options();
$locator = ['lobs' => 'locator'] + options();
$queryCost = function (array $options) use ($connection, $query, $sid): int {
    drain($connection->query($query, [], $options)['cursor']);

    return roundTrips($sid, fn () => drain($connection->query($query, [], $options)['cursor']));
};
$queryExtra = $queryCost($inline) - $queryCost($locator);

foreach ($kinds as $kind => $open) {
    $fetchCost = function (array $options) use ($open, $connection, $sid): int {
        [$cursor, $parent] = $open($connection, $options);

        return roundTrips($sid, fn () => drain($cursor));
    };

    $cursorExtra = $fetchCost($inline) - $fetchCost($locator);

    echo $kind, ": $cursorExtra more, a query $queryExtra more", PHP_EOL;
}
?>
--CLEAN--
<?php
require __DIR__ . '/connect.inc';

connection(['standalone' => true])->execute('drop table if exists inline_cursor_lobs purge', [], options());
?>
--EXPECT--
a ref cursor: 3 more, a query 3 more
a nested cursor: 3 more, a query 3 more
an implicit result: 3 more, a query 3 more
