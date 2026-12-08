--TEST--
logs on a new Session for the connect after a standalone Connection closed
--SKIPIF--
<?php require __DIR__ . '/skipif.inc'; ?>
--FILE--
<?php
require __DIR__ . '/connect.inc';

$first = connection(['standalone' => true]);
$firstSession = session($first);
$first->close();

$next = connection(['standalone' => true]);

echo session($next) === $firstSession ? 'same session' : 'new session', PHP_EOL;
?>
--EXPECT--
new session
