<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Statement;

/**
 * How CLOB, NCLOB and BLOB values reach PHP: as `Lob` objects, or inline as
 * a string.
 */
enum LobMode: string
{
    case Locator = 'locator';
    case Inline = 'inline';
}
