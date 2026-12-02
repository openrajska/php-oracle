--TEST--
takes one round trip to commit or roll back
--SKIPIF--
<?php require __DIR__ . '/skipif.inc'; ?>
--FILE--
<?php
require __DIR__ . '/connect.inc';

$connection = connection(['standalone' => true]);
$connection->execute('create table end_rows (id number(10))', [], options());
$sid = sid($connection);

foreach (['commit', 'rollback'] as $end) {
    $connection->execute('insert into end_rows (id) values (1)', [], ['autocommit' => false] + options());

    echo $end, ': ', roundTrips($sid, $connection->$end(...)), PHP_EOL;
}
?>
--CLEAN--
<?php
require __DIR__ . '/connect.inc';

connection(['standalone' => true])->execute('drop table if exists end_rows purge', [], options());
?>
--EXPECT--
commit: 1
rollback: 1
