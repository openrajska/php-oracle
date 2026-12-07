--TEST--
rolls back at release a transaction a failed call came after
--SKIPIF--
<?php require __DIR__ . '/skipif.inc'; ?>
--FILE--
<?php
require __DIR__ . '/connect.inc';

use Rajska\Oracle\Database\Extension\Exception;

$pool = ['maxConnections' => 1];
$open = ['autocommit' => false] + options();
endFirstLoans($pool);

releaseRows('failed_release_rows');
$connection = connection($pool);
$connection->execute("update failed_release_rows set note = 'open' where id = 1", [], $open);
try {
    $connection->execute('insert into failed_release_rows (id) values (1)', [], $open);
} catch (Exception $e) {
}
$connection->close();
echo 'a failed execute: ', releaseOutcome('failed_release_rows'), PHP_EOL;

releaseRows('failed_release_rows');
$connection = connection($pool);
$connection->execute("update failed_release_rows set note = 'open' where id = 1", [], $open);
try {
    $connection->executeMany('insert into failed_release_rows (id) values (:id)', [['id' => 2], ['id' => 1]], $open);
} catch (Exception $e) {
}
$connection->close();
echo 'a failed executeMany(): ', releaseOutcome('failed_release_rows'), PHP_EOL;
?>
--CLEAN--
<?php
require __DIR__ . '/connect.inc';
connection(['standalone' => true])->execute('drop table if exists failed_release_rows', [], options());
?>
--EXPECT--
a failed execute: rolled back
a failed executeMany(): rolled back
