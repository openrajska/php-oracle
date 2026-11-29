<?php

// Runs from the directory of an application that required Core, with the
// Extension loaded: connects through Core and checks the row a query returns.

declare(strict_types = 1);

use Rajska\Oracle\Database\ConnectionConfig;
use Rajska\Oracle\Database\Oracle;

require getcwd() . '/vendor/autoload.php';

$connection = Oracle::connect(new ConnectionConfig(
    dsn: (string) getenv('ORACLE_CONNECT_STRING'),
    user: (string) getenv('ORACLE_USER'),
    password: (string) getenv('ORACLE_PASSWORD'),
));

$row = $connection->select(
    'select :name as name, 6 * 7 as answer from dual',
    ['name' => 'smoke'],
)->first();

$expected = ['NAME' => 'smoke', 'ANSWER' => 42];
if ($row !== $expected) {
    fwrite(STDERR, 'Expected ' . var_export($expected, true) . ', got ' . var_export($row, true) . PHP_EOL);
    exit(1);
}

echo 'Core ' . Composer\InstalledVersions::getPrettyVersion('openrajska/php-oracledb')
    . ' with oracledb ' . phpversion('oracledb')
    . ' on Oracle ' . $connection->serverVersion() . ': ' . json_encode($row) . PHP_EOL;
