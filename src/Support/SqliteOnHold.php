<?php

declare(strict_types=1);

namespace Station0\Support;

/**
 * A write refused because the store's file is being repaired, or is too
 * damaged to be written to (SqliteRepair::assertWritable()). The repair has
 * logged why, so callers drop the write without a line of their own.
 */
final class SqliteOnHold extends \RuntimeException
{
}
