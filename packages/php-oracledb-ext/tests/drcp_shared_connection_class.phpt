--TEST--
shares one DRCP connection class between two processes that name none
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

function queryFromAnotherProcess(): void
{
    $code = sprintf(
        'require %s; $c = connection(["dsn" => %s]); $c->query("select 1 from dual", [], options())["cursor"]->fetchBatch(); $c->close();',
        var_export(__DIR__ . '/connect.inc', true),
        var_export((getenv('ORACLE_CONNECT_STRING') ?: 'localhost:1521/FREEPDB1') . ':pooled', true),
    );
    $php = escapeshellarg(getenv('TEST_PHP_EXECUTABLE') ?: PHP_BINARY);

    exec("$php " . getenv('TEST_PHP_EXTRA_ARGS') . ' -r ' . escapeshellarg($code) . ' 2>&1', $output);

    echo implode(PHP_EOL, $output);
}

/** @return list<string> */
function grown(array $before, array $after): array
{
    return array_keys(array_filter($after, fn (int $requests, string $class): bool => $requests > ($before[$class] ?? 0), ARRAY_FILTER_USE_BOTH));
}

$beforeFirst = requestsPerClass();
queryFromAnotherProcess();
$afterFirst = requestsPerClass();
queryFromAnotherProcess();
$afterSecond = requestsPerClass();

echo implode(', ', grown($beforeFirst, $afterFirst)), PHP_EOL;
echo implode(', ', grown($afterFirst, $afterSecond)), PHP_EOL;
?>
--EXPECT--
SYSTEM.RAJSKA:system
SYSTEM.RAJSKA:system
