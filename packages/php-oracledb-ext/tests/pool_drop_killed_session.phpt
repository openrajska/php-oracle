--TEST--
should not be able to give a killed Session to the next connect
--SKIPIF--
<?php require __DIR__ . '/skipif.inc'; ?>
--FILE--
<?php
require __DIR__ . '/connect.inc';

use Rajska\Oracle\Database\Extension\Exception;

$pool = ['maxConnections' => 1];
// The crate ends a Session's first loan with a round trip of its own, which
// would drop a killed Session by itself: kill each on a later loan.
connection($pool)->close();
foreach (['kill immediate' => true, 'kill' => false] as $case => $immediate) {
    $connection = connection($pool);
    $session = session($connection);
    kill($session, $immediate);
    try {
        $connection->execute('select 1 from dual', [], options());
    } catch (Exception $e) {
    }

    $connection->close();

    echo "$case: ", session(connection($pool)) === $session ? 'killed session handed out' : 'killed session dropped', PHP_EOL;
}
?>
--EXPECT--
kill immediate: killed session dropped
kill: killed session dropped
