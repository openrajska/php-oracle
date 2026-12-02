--TEST--
should be able to read a lob within the prefetch size from any cursor without a round trip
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
use Rajska\Oracle\Database\Extension\Lob;

require __DIR__ . '/connect.inc';

function read(Lob $lob): string
{
    $contents = '';
    while (($chunk = $lob->readChunk()) !== '') {
        $contents .= $chunk;
    }

    return $contents;
}

$query = 'select text_value, to_nclob(text_value) as national_value, binary_value from prefetched_lobs';
// The parent of a nested cursor stays open while its cursor is read.
$kinds = [
    'a query' => fn (Connection $c) => [$c->execute($query, [], options())['cursor'], null],
    'a ref cursor' => fn (Connection $c) => [$c->execute("begin open :o for $query; end;", ['o' => new RefCursor()], options())['outValues']['o'][0], null],
    'a nested cursor' => function (Connection $c) use ($query): array {
        $parent = $c->execute("select cursor($query) as nested_rows from dual", [], options())['cursor'];

        return [$parent->fetchBatch()[0]['NESTED_ROWS'], $parent];
    },
    'an implicit result' => fn (Connection $c) => [$c->execute("declare c sys_refcursor; begin open c for $query; dbms_sql.return_result(c); end;", [], options())['implicitResults'][0], null],
];
$connection = connection(['standalone' => true]);
$connection->execute('create table prefetched_lobs (text_value clob, binary_value blob)', [], options());
$connection->execute("insert into prefetched_lobs values (unistr('Hello, LOB! A\\00e7\\00e3o \\65e5\\672c'), hextoraw('DEADBEEF'))", [], options());
$sid = sid($connection);

foreach ($kinds as $kind => $open) {
    [$cursor, $parent] = $open($connection);
    $lobs = $cursor->fetchBatch()[0];
    $contents = [];

    $trips = roundTrips($sid, function () use ($lobs, &$contents): void {
        $contents = array_map(read(...), $lobs);
    });

    echo $kind, ': ', $contents['TEXT_VALUE'], ' | ', $contents['NATIONAL_VALUE'], ' | ', bin2hex($contents['BINARY_VALUE']), ' in ', $trips, PHP_EOL;
}
?>
--CLEAN--
<?php
require __DIR__ . '/connect.inc';

connection(['standalone' => true])->execute('drop table if exists prefetched_lobs purge', [], options());
?>
--EXPECT--
a query: Hello, LOB! Ação 日本 | Hello, LOB! Ação 日本 | deadbeef in 0
a ref cursor: Hello, LOB! Ação 日本 | Hello, LOB! Ação 日本 | deadbeef in 0
a nested cursor: Hello, LOB! Ação 日本 | Hello, LOB! Ação 日本 | deadbeef in 0
an implicit result: Hello, LOB! Ação 日本 | Hello, LOB! Ação 日本 | deadbeef in 0
