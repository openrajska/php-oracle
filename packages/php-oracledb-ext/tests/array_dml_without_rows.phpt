--TEST--
makes no round trip for an array dml without rows
--SKIPIF--
<?php require __DIR__ . '/skipif.inc'; ?>
--FILE--
<?php
require __DIR__ . '/connect.inc';

$connection = connection(['standalone' => true]);
$sid = sid($connection);
$result = null;

$trips = roundTrips($sid, function () use ($connection, &$result): void {
    $result = $connection->executeMany('insert into no_such_table (id) values (:id)', [], options());
});

echo 'round trips: ', $trips, PHP_EOL;
echo 'rows: ', $result['rowCount'], PHP_EOL;
?>
--EXPECT--
round trips: 0
rows: 0
