--TEST--
reads fetch size rows per round trip from a query, a REF CURSOR and an implicit result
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

$levels = 'select level n from dual connect by level <= 25';
$kinds = [
    'a query' => fn (Connection $c, array $o) => $c->execute($levels, [], $o)['cursor'],
    'a ref cursor' => fn (Connection $c, array $o) => $c->execute("begin open :o for $levels; end;", ['o' => new RefCursor()], $o)['outValues']['o'][0],
    'an implicit result' => fn (Connection $c, array $o) => $c->execute("declare c sys_refcursor; begin open c for $levels; dbms_sql.return_result(c); end;", [], $o)['implicitResults'][0],
];
$options = ['fetchSize' => 10, 'autocommit' => false] + options();
$connection = connection(['standalone' => true]);
$sid = sid($connection);

foreach ($kinds as $kind => $open) {
    $sizes = [];

    $trips = roundTrips($sid, function () use ($open, $connection, $options, &$sizes): void {
        $cursor = $open($connection, $options);
        while (($batch = $cursor->fetchBatch()) !== []) {
            $sizes[] = count($batch);
        }
    });

    echo $kind, ': batches of ', implode(', ', $sizes), ' in ', $trips, PHP_EOL;
}
?>
--EXPECT--
a query: batches of 10, 10, 5 in 3
a ref cursor: batches of 10, 10, 5 in 4
an implicit result: batches of 10, 10, 5 in 4
