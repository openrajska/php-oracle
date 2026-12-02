--TEST--
should not be able to hand a temporary Lob still held at release to the next owner of the Session
--SKIPIF--
<?php require __DIR__ . '/skipif.inc'; ?>
--FILE--
<?php
require __DIR__ . '/connect.inc';
require __DIR__ . '/binds.inc';

use Rajska\Oracle\Database\Binds\In;
use Rajska\Oracle\Database\Binds\Out;

$temporaryLobs = <<<'SQL'
    select nvl(sum(t.cache_lobs + t.nocache_lobs + t.abstract_lobs), 0) as n
      from v$temporary_lobs t
      join v$session s on s.sid = t.sid
     where s.audsid = userenv('sessionid')
    SQL;
$pool = ['maxConnections' => 1];
$connection = connection($pool);
$session = session($connection);
$held = $connection->execute('begin :o := :i; end;', ['i' => new In\Clob('held'), 'o' => new Out\Clob()], options())['outValues']['o'];
$connection->close();

$next = connection($pool);

echo count($held), ' lob held', PHP_EOL;
echo session($next) === $session ? 'same session' : 'new session', PHP_EOL;
echo 'temporary lobs: ', $next->query($temporaryLobs, [], options())['cursor']->fetchBatch()[0]['N'], PHP_EOL;
?>
--EXPECT--
1 lob held
same session
temporary lobs: 0
