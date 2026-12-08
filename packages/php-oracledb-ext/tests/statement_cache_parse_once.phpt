--TEST--
parses a repeated statement once with the default statement cache
--SKIPIF--
<?php require __DIR__ . '/skipif.inc'; ?>
--FILE--
<?php
require __DIR__ . '/connect.inc';

$connection = connection(['statementCacheSize' => 20]);
$sid = sid($connection);

$parses = parses($sid, function () use ($connection): void {
    $connection->query('select :n * 2 doubled from dual', ['n' => 1], options())['cursor']->fetchBatch();
    $connection->query('select :n * 2 doubled from dual', ['n' => 2], options())['cursor']->fetchBatch();
    $connection->query('select :n * 2 doubled from dual', ['n' => 3], options())['cursor']->fetchBatch();
});

echo $parses, PHP_EOL;
?>
--EXPECT--
1
