--TEST--
fetches a nested cursor with the fetch size of its execution
--SKIPIF--
<?php require __DIR__ . '/skipif.inc'; ?>
--FILE--
<?php
require __DIR__ . '/connect.inc';

$sql = 'select cursor(select level / 2 as half from dual connect by level <= 7) as halves from dual';
$connection = connection(['standalone' => true]);
$sid = sid($connection);
$parent = $connection->query($sql, [], ['fetchSize' => 3] + options())['cursor'];
$halves = $parent->fetchBatch()[0]['HALVES'];
$sizes = [];

$trips = roundTrips($sid, function () use ($halves, &$sizes): void {
    while (($batch = $halves->fetchBatch()) !== []) {
        $sizes[] = count($batch);
    }
});

echo 'batches of ', implode(', ', $sizes), ' in ', $trips, PHP_EOL;
?>
--EXPECT--
batches of 3, 3, 1 in 3
