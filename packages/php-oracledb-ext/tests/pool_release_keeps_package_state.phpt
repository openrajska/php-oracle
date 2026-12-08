--TEST--
keeps package state on a Session given back to the Pool
--SKIPIF--
<?php require __DIR__ . '/skipif.inc'; ?>
--FILE--
<?php
require __DIR__ . '/connect.inc';

$admin = connection(['standalone' => true]);
$admin->execute('create or replace package release_counter as function bump return number; end;', [], options());
$admin->execute(<<<'SQL'
    create or replace package body release_counter as
        g_counter number := 0;

        function bump return number is
        begin
            g_counter := g_counter + 1;
            return g_counter;
        end;
    end;
    SQL, [], options());
$bump = fn ($connection) => $connection->query('select release_counter.bump as n from dual', [], options())['cursor']->fetchBatch()[0]['N'];
$pool = ['maxConnections' => 1];
$first = connection($pool);
$session = session($first);
$bump($first);
$first->close();

$second = connection($pool);

echo session($second) === $session ? 'same session' : 'new session', PHP_EOL;
echo 'counter: ', $bump($second), PHP_EOL;
?>
--CLEAN--
<?php
require __DIR__ . '/connect.inc';
connection(['standalone' => true])->execute('drop package if exists release_counter', [], options());
?>
--EXPECT--
same session
counter: 2
