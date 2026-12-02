--TEST--
sends the commit of autocommit with the dml, in the same round trip
--SKIPIF--
<?php require __DIR__ . '/skipif.inc'; ?>
--FILE--
<?php
require __DIR__ . '/connect.inc';

$insert = 'insert into autocommit_rows (id) values (:id)';
$connection = connection(['standalone' => true]);
$connection->execute('create table autocommit_rows (id number(10) primary key)', [], options());
$sid = sid($connection);
$connection->execute($insert, ['id' => 1], options());

foreach (['with autocommit' => [2, true], 'without autocommit' => [3, false]] as $case => [$id, $autocommit]) {
    $trips = roundTrips($sid, fn () => $connection->execute($insert, ['id' => $id], ['autocommit' => $autocommit] + options()));

    echo $case, ': ', $trips, PHP_EOL;
}
?>
--CLEAN--
<?php
require __DIR__ . '/connect.inc';

connection(['standalone' => true])->execute('drop table if exists autocommit_rows purge', [], options());
?>
--EXPECT--
with autocommit: 1
without autocommit: 1
