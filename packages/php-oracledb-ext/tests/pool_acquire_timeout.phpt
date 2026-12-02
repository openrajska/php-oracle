--TEST--
makes a connect wait the acquire timeout and fail when every Session is held
--SKIPIF--
<?php require __DIR__ . '/skipif.inc'; ?>
--FILE--
<?php
require __DIR__ . '/connect.inc';

use Rajska\Oracle\Database\Extension\Exception;

$pool = ['maxConnections' => 3, 'acquireTimeout' => 250];
$held = [connection($pool), connection($pool), connection($pool)];
$started = hrtime(true);

try {
    connection($pool);
} catch (Exception $e) {
    $waited = (hrtime(true) - $started) / 1e9;
    echo $e->kind, PHP_EOL;
    echo $waited >= 0.25 && $waited < 1.25 ? 'waited the acquire timeout' : "waited $waited s", PHP_EOL;
}
echo count(array_unique(array_map(session(...), $held))), ' sessions held', PHP_EOL;
?>
--EXPECT--
pool_exhausted
waited the acquire timeout
3 sessions held
