--TEST--
should not be able to lend one Session to two Connections held at once
--SKIPIF--
<?php require __DIR__ . '/skipif.inc'; ?>
--FILE--
<?php
require __DIR__ . '/connect.inc';

$pool = ['maxConnections' => 2];
$first = connection($pool);

$second = connection($pool);

echo session($second) === session($first) ? 'one session' : 'two sessions', PHP_EOL;
?>
--EXPECT--
two sessions
