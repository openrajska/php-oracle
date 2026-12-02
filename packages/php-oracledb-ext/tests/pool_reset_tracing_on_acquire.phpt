--TEST--
should not be able to hand tracing to the next owner of the Session
--SKIPIF--
<?php require __DIR__ . '/skipif.inc'; ?>
--FILE--
<?php
require __DIR__ . '/connect.inc';

$pool = ['maxConnections' => 1];
$tracing = <<<'SQL'
    select sys_context('userenv', 'module') module,
           sys_context('userenv', 'action') action,
           sys_context('userenv', 'client_identifier') client_identifier,
           sys_context('userenv', 'client_info') client_info
      from dual
    SQL;
foreach (['sent' => true, 'still pending' => false] as $case => $sent) {
    $first = connection($pool);
    $session = session($first);
    $first->trace(['module' => 'A', 'action' => 'A', 'clientIdentifier' => 'A', 'clientInfo' => 'A']);
    if ($sent) {
        session($first);
    }
    $first->close();

    $second = connection($pool);

    echo "$case: ", session($second) === $session ? 'same session, ' : 'new session, ';
    echo json_encode($second->query($tracing, [], options())['cursor']->fetchBatch()[0]), PHP_EOL;
    $second->close();
}
?>
--EXPECT--
sent: same session, {"MODULE":null,"ACTION":null,"CLIENT_IDENTIFIER":null,"CLIENT_INFO":null}
still pending: same session, {"MODULE":null,"ACTION":null,"CLIENT_IDENTIFIER":null,"CLIENT_INFO":null}
