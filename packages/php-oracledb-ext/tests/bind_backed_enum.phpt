--TEST--
should be able to bind a backed enum as its backing value
--SKIPIF--
<?php require __DIR__ . '/skipif.inc'; ?>
--FILE--
<?php
require __DIR__ . '/connect.inc';

enum Priority: int
{
    case Low = 1;
    case High = 2;
}

$connection = connection();

$row = $connection->query('select :priority as priority from dual', ['priority' => Priority::High], options())['cursor']->fetchBatch()[0];

var_dump($row['PRIORITY']);
?>
--EXPECT--
int(2)
