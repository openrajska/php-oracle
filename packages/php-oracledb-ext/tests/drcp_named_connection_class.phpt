--TEST--
should be able to name the DRCP connection class it is given
--SKIPIF--
<?php
require __DIR__ . '/skipif.inc';

try {
    connection(['dsn' => (getenv('ORACLE_CONNECT_STRING') ?: 'localhost:1521/FREEPDB1') . ':pooled'])->close();
} catch (Throwable $e) {
    die('skip no DRCP: ' . $e->getMessage());
}
?>
--FILE--
<?php
require __DIR__ . '/connect.inc';

/** @return array<string, int> */
function requestsPerClass(): array
{
    $admin = connection([
        'dsn' => getenv('ORACLE_ADMIN_CONNECT_STRING') ?: 'localhost:1521/FREE',
        'user' => getenv('ORACLE_ADMIN_USER') ?: 'system',
        'password' => getenv('ORACLE_ADMIN_PASSWORD') ?: 'oracle',
        'standalone' => true,
    ]);
    $rows = $admin->query('select cclass_name, num_requests from v$cpool_cc_stats', [], options())['cursor']->fetchBatch();
    $admin->close();

    return array_column($rows, 'NUM_REQUESTS', 'CCLASS_NAME');
}

$class = strtoupper(getenv('ORACLE_USER') ?: 'system') . '.RAJSKA41';
$before = requestsPerClass();
$connection = connection([
    'dsn' => (getenv('ORACLE_CONNECT_STRING') ?: 'localhost:1521/FREEPDB1') . ':pooled',
    'drcpConnectionClass' => 'RAJSKA41',
    'standalone' => true,
]);

$connection->query('select 1 from dual', [], options())['cursor']->fetchBatch();

$after = requestsPerClass();
echo ($after[$class] ?? 0) > ($before[$class] ?? 0) ? "$class grew" : "$class did not grow", PHP_EOL;
?>
--EXPECT--
SYSTEM.RAJSKA41 grew
