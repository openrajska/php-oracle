--TEST--
should be able to give a released Session to the next connect
--SKIPIF--
<?php require __DIR__ . '/skipif.inc'; ?>
--FILE--
<?php
require __DIR__ . '/connect.inc';

$pool = ['maxConnections' => 1, 'acquireTimeout' => 250];
$held = connection($pool);
$session = session($held);

$held->close();

echo session(connection($pool)) === $session ? 'same session' : 'new session', PHP_EOL;
?>
--EXPECT--
same session
