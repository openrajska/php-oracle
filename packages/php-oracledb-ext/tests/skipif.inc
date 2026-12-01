<?php

if (!extension_loaded('oracledb')) {
    die('skip the oracledb extension is not loaded');
}

require __DIR__ . '/connect.inc';

try {
    connection()->close();
} catch (Throwable $e) {
    die('skip no database: ' . $e->getMessage());
}
