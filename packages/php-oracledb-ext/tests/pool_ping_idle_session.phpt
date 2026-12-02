--TEST--
should be able to ping a session idle for longer than the ping interval
--SKIPIF--
<?php require __DIR__ . '/skipif.inc'; ?>
--FILE--
<?php
require __DIR__ . '/connect.inc';

use Rajska\Oracle\Database\Extension\Connection;

function session(Connection $connection): string
{
    $sql = "select sid || ',' || serial# as id from v\$session where sid = sys_context('userenv', 'sid')";

    return $connection->query($sql, [], options())['cursor']->fetchBatch()[0]['ID'];
}

$pool = ['maxConnections' => 2, 'pingInterval' => 1000];
// The crate ends a Session's first loan with a round trip of its own, which
// would drop a killed Session without a ping: kill one on its second loan.
$firstLoan = connection($pool);
$secondLoan = connection($pool);
$firstLoan->close();
$secondLoan->close();
$live = connection($pool);
$killed = connection($pool);
$liveSession = session($live);
$killedSession = session($killed);
connection(['standalone' => true])->execute("alter system kill session '$killedSession'", [], options());
$live->close();
$killed->close();
usleep(1_500_000);

$first = connection($pool);
$second = connection($pool);
$sessions = [session($first), session($second)];

echo in_array($liveSession, $sessions, true) ? 'live session kept' : 'live session lost', PHP_EOL;
echo in_array($killedSession, $sessions, true) ? 'killed session handed out' : 'killed session dropped', PHP_EOL;
?>
--EXPECT--
live session kept
killed session dropped
