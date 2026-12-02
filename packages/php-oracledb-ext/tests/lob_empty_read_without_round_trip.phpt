--TEST--
should be able to read an empty lob without a round trip
--SKIPIF--
<?php require __DIR__ . '/skipif.inc'; ?>
--FILE--
<?php
require __DIR__ . '/connect.inc';

$connection = connection(['standalone' => true]);
$connection->execute('create table empty_lobs (text_value clob, binary_value blob)', [], options());
$connection->execute('insert into empty_lobs values (empty_clob(), empty_blob())', [], options());
$sid = sid($connection);

foreach (['CLOB' => 'text_value', 'NCLOB' => 'to_nclob(text_value)', 'BLOB' => 'binary_value'] as $type => $column) {
    $lob = $connection->query("select $column as v from empty_lobs", [], options())['cursor']->fetchBatch()[0]['V'];
    $chunk = null;

    $trips = roundTrips($sid, function () use ($lob, &$chunk): void {
        $chunk = $lob->readChunk();
    });

    echo $type, ': ', var_export($chunk, true), ' in ', $trips, PHP_EOL;
}
?>
--CLEAN--
<?php
require __DIR__ . '/connect.inc';

connection(['standalone' => true])->execute('drop table if exists empty_lobs purge', [], options());
?>
--EXPECT--
CLOB: '' in 0
NCLOB: '' in 0
BLOB: '' in 0
