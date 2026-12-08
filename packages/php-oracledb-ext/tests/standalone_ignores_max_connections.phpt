--TEST--
should be able to hold more standalone Sessions than max connections
--SKIPIF--
<?php require __DIR__ . '/skipif.inc'; ?>
--FILE--
<?php
require __DIR__ . '/connect.inc';

$standalone = ['standalone' => true, 'maxConnections' => 1, 'acquireTimeout' => 250];
$first = connection($standalone);

$second = connection($standalone);

echo session($second) === session($first) ? 'same session' : 'two sessions', PHP_EOL;
?>
--EXPECT--
two sessions
