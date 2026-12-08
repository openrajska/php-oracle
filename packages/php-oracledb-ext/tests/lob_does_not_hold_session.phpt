--TEST--
should not be able to keep a Session on loan through a Lob
--SKIPIF--
<?php require __DIR__ . '/skipif.inc'; ?>
--FILE--
<?php
require __DIR__ . '/connect.inc';

use Rajska\Oracle\Database\Extension\Exception;

$pool = ['maxConnections' => 1, 'acquireTimeout' => 500];
$connection = connection($pool);
$cursor = $connection->query("select to_clob('text') as c from dual", [], options())['cursor'];
$lob = $cursor->fetchBatch()[0]['C'];
unset($connection, $cursor);

connection($pool)->close();

echo 'connected', PHP_EOL;
try {
    $lob->readChunk();
} catch (Exception $e) {
    echo $e->kind, ': ', $e->getMessage(), PHP_EOL;
}
?>
--EXPECT--
connected
usage: The Connection is closed.
