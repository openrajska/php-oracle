--TEST--
rolls back at the close of a standalone Connection and never commits
--SKIPIF--
<?php require __DIR__ . '/skipif.inc'; ?>
--FILE--
<?php
require __DIR__ . '/connect.inc';

$open = ['autocommit' => false] + options();

releaseRows('standalone_release_rows');
$connection = connection(['standalone' => true]);
$connection->execute("update standalone_release_rows set note = 'open' where id = 1", [], $open);
$connection->close();
echo releaseOutcome('standalone_release_rows'), PHP_EOL;
?>
--CLEAN--
<?php
require __DIR__ . '/connect.inc';
connection(['standalone' => true])->execute('drop table if exists standalone_release_rows', [], options());
?>
--EXPECT--
rolled back
