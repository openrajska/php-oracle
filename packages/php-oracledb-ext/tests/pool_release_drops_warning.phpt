--TEST--
should not be able to hand a compilation warning to the next owner of the Session
--SKIPIF--
<?php require __DIR__ . '/skipif.inc'; ?>
--FILE--
<?php
require __DIR__ . '/connect.inc';

$pool = ['maxConnections' => 1];
$first = connection($pool);
$session = session($first);
$first->execute('create or replace procedure release_invalid_unit is begin no_such_thing; end;', [], options());
$first->close();

$second = connection($pool);

echo session($second) === $session ? 'same session' : 'new session', PHP_EOL;
var_dump($second->execute('select 1 from dual', [], options())['warning']);
var_dump($second->execute('begin null; end;', [], options())['warning']);
?>
--CLEAN--
<?php
require __DIR__ . '/connect.inc';
connection(['standalone' => true])->execute('drop procedure if exists release_invalid_unit', [], options());
?>
--EXPECT--
same session
NULL
NULL
