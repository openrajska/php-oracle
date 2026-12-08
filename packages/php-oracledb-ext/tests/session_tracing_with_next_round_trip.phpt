--TEST--
sets the tracing without a round trip of its own and sends it with the next one
--SKIPIF--
<?php require __DIR__ . '/skipif.inc'; ?>
--FILE--
<?php
require __DIR__ . '/connect.inc';

function module(int $sid): ?string
{
    $sql = 'select module from v$session where sid = :sid';

    return connection(['standalone' => true])->query($sql, ['sid' => $sid], options())['cursor']->fetchBatch()[0]['MODULE'];
}

$connection = connection(['standalone' => true]);
$connection->trace(['module' => 'billing', 'action' => null, 'clientIdentifier' => null, 'clientInfo' => null]);
$sid = sid($connection);
$tracing = ['module' => 'reports', 'action' => null, 'clientIdentifier' => null, 'clientInfo' => null];

$trips = roundTrips($sid, fn () => $connection->trace($tracing));
$pending = module($sid);
sid($connection);

echo 'round trips: ', $trips, PHP_EOL;
echo 'module before the next round trip: ', var_export($pending, true), PHP_EOL;
echo 'module after it: ', var_export(module($sid), true), PHP_EOL;
?>
--EXPECT--
round trips: 0
module before the next round trip: 'billing'
module after it: 'reports'
