--TEST--
logs a standalone Session off at close and logs on a new one for the next connect
--SKIPIF--
<?php require __DIR__ . '/skipif.inc'; ?>
--FILE--
<?php
require __DIR__ . '/connect.inc';

function loggedOn(string $session): bool
{
    [$sid, $serial] = explode(',', $session);
    $observer = connection(['standalone' => true]);
    $sql = 'select count(*) as n from v$session where sid = :sid and serial# = :serial';
    $count = $observer->query($sql, ['sid' => (int) $sid, 'serial' => (int) $serial], options())['cursor']->fetchBatch()[0]['N'];
    $observer->close();

    return (int) $count === 1;
}

$standalone = ['standalone' => true];
$first = connection($standalone);
$firstSession = session($first);

$first->close();

$deadline = microtime(true) + 5;
while (loggedOn($firstSession) && microtime(true) < $deadline) {
    usleep(50_000);
}
echo loggedOn($firstSession) ? 'still logged on' : 'logged off', PHP_EOL;
echo session(connection($standalone)) === $firstSession ? 'same session' : 'new session', PHP_EOL;
?>
--EXPECT--
logged off
new session
