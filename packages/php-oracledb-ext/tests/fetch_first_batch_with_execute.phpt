--TEST--
should be able to run a query of up to fetch size rows in one round trip
--SKIPIF--
<?php require __DIR__ . '/skipif.inc'; ?>
--FILE--
<?php
require __DIR__ . '/connect.inc';

$cases = [
    'one row at the default fetch size' => [1, 100, true],
    '99 rows at the default fetch size' => [99, 100, true],
    '100 rows at the default fetch size' => [100, 100, true],
    '3 rows at a fetch size of 3' => [3, 3, true],
    '3 rows at a fetch size of 3 without autocommit' => [3, 3, false],
];
$connection = connection(['standalone' => true]);
$sid = sid($connection);

foreach ($cases as $case => [$count, $fetchSize, $autocommit]) {
    $rows = [];

    $trips = roundTrips($sid, function () use ($connection, $count, $fetchSize, $autocommit, &$rows): void {
        $options = ['fetchSize' => $fetchSize, 'autocommit' => $autocommit] + options();
        $cursor = $connection->query('select level n from dual connect by level <= :n', ['n' => $count], $options)['cursor'];
        while (($batch = $cursor->fetchBatch()) !== []) {
            array_push($rows, ...$batch);
        }
        $cursor->close();
    });

    echo $case, ': ', count($rows), ' rows in ', $trips, PHP_EOL;
}
?>
--EXPECT--
one row at the default fetch size: 1 rows in 1
99 rows at the default fetch size: 99 rows in 1
100 rows at the default fetch size: 100 rows in 1
3 rows at a fetch size of 3: 3 rows in 1
3 rows at a fetch size of 3 without autocommit: 3 rows in 1
