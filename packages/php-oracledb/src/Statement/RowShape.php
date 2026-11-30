<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Statement;

/**
 * How a Cursor shapes its rows: keyed by column name, or a list in column
 * order.
 */
enum RowShape: string
{
    case Assoc = 'assoc';
    case List = 'list';
}
