<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database;

use Rajska\Oracle\Database\Driver\ExtensionManager;

/**
 * The entry point.
 */
final class Oracle
{
    /**
     * Opens a Connection with a Session of its own.
     */
    public static function connect(ConnectionConfig $config): Connection
    {
        return new Connection(new ExtensionManager()->connect($config), $config);
    }
}
