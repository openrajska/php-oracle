--TEST--
sends a thousand rows and their commit under autocommit in one round trip
--SKIPIF--
<?php require __DIR__ . '/skipif.inc'; ?>
--FILE--
<?php
require __DIR__ . '/connect.inc';

$rows = array_map(fn (int $id): array => ['id' => $id, 'code' => "c$id"], range(1, 1000));
$connection = connection(['standalone' => true]);
$connection->execute('create table batch_rows (id number(10) primary key, code varchar2(10) not null)', [], options());
$sid = sid($connection);
$result = null;

$trips = roundTrips($sid, function () use ($connection, $rows, &$result): void {
    $result = $connection->executeMany('insert into batch_rows (id, code) values (:id, :code)', $rows, options());
});

$committed = connection(['standalone' => true])->query('select count(*) as n from batch_rows', [], options())['cursor']->fetchBatch()[0]['N'];
echo 'round trips: ', $trips, PHP_EOL;
echo 'rows: ', $result['rowCount'], PHP_EOL;
echo 'committed: ', $committed, PHP_EOL;
?>
--CLEAN--
<?php
require __DIR__ . '/connect.inc';

connection(['standalone' => true])->execute('drop table if exists batch_rows purge', [], options());
?>
--EXPECT--
round trips: 1
rows: 1000
committed: 1000
