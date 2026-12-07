--TEST--
rolls back when the Connection is destroyed
--SKIPIF--
<?php require __DIR__ . '/skipif.inc'; ?>
--FILE--
<?php
require __DIR__ . '/connect.inc';

$pool = ['maxConnections' => 1];
$open = ['autocommit' => false] + options();
endFirstLoans($pool);

releaseRows('destroyed_release_rows');
$connection = connection($pool);
$connection->execute("update destroyed_release_rows set note = 'open' where id = 1", [], $open);
$connection = null;
echo releaseOutcome('destroyed_release_rows'), PHP_EOL;
?>
--CLEAN--
<?php
require __DIR__ . '/connect.inc';
connection(['standalone' => true])->execute('drop table if exists destroyed_release_rows', [], options());
?>
--EXPECT--
rolled back
