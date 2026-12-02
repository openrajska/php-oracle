--TEST--
parses a repeated statement once unless the statement cache is off
--SKIPIF--
<?php require __DIR__ . '/skipif.inc'; ?>
--FILE--
<?php
require __DIR__ . '/connect.inc';

$observer = connection(['standalone' => true]);
$parses = function (int $sid) use ($observer): int {
    $sql = <<<'SQL'
        select s.value
          from v$sesstat s
          join v$statname n on n.statistic# = s.statistic#
         where n.name = 'parse count (total)'
           and s.sid = :sid
        SQL;

    return (int) $observer->query($sql, ['sid' => $sid], options())['cursor']->fetchBatch()[0]['VALUE'];
};
foreach (['the default statement cache' => 20, 'statementCacheSize 0' => 0] as $case => $size) {
    $connection = connection(['statementCacheSize' => $size]);
    $sid = sid($connection);
    $before = $parses($sid);

    foreach ([1, 2, 3] as $n) {
        $connection->query('select :n * 2 doubled from dual', ['n' => $n], options())['cursor']->fetchBatch();
    }

    echo "parses with $case: ", $parses($sid) - $before, PHP_EOL;
}
?>
--EXPECT--
parses with the default statement cache: 1
parses with statementCacheSize 0: 3
