<?php

use Rajska\Oracle\Database\Extension\Connection;

function connection(array $pool = []): Connection
{
    return Connection::connect(
        [
            'dsn' => getenv('ORACLE_CONNECT_STRING') ?: 'localhost:1521/FREEPDB1',
            'user' => getenv('ORACLE_USER') ?: 'system',
            'password' => getenv('ORACLE_PASSWORD') ?: 'oracle',
            'proxyUser' => null,
            'walletLocation' => null,
            'walletPassword' => null,
            'configDir' => null,
            'connectTimeout' => 5000,
            'drcpConnectionClass' => null,
            'maxConnections' => 1,
            'acquireTimeout' => 5000,
            'pingInterval' => 60000,
            'statementCacheSize' => 20,
            'standalone' => false,
            ...$pool,
        ],
        [
            'tracing' => ['module' => null, 'action' => null, 'clientIdentifier' => null, 'clientInfo' => null],
            'callTimeout' => null,
        ],
    );
}

function options(): array
{
    return [
        'autocommit' => true,
        'timeout' => null,
        'fetchSize' => 100,
        'numbers' => 'exact',
        'temporals' => 'object',
        'lobs' => 'locator',
        'rowShape' => 'assoc',
        'keyCase' => 'native',
    ];
}
