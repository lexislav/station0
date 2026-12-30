<?php

declare(strict_types=1);

namespace Station0\Support;

/**
 * PHP's time limit for one piece of long work, then the process's own again.
 * A limit left behind would cut short whatever runs after it (the rest of a
 * console command, a test suite). The only place that calls set_time_limit();
 * hosts that disable the function keep the limit they have.
 */
final class TimeLimit
{
    /** Allow $seconds from now (0 = unlimited). Returns the limit to give back to restore(), in `finally`. */
    public static function start(int $seconds): int
    {
        $before = (int) ini_get('max_execution_time');
        self::set($seconds);
        return $before;
    }

    /** The limit start() returned, counted from now. */
    public static function restore(int $before): void
    {
        self::set($before);
    }

    private static function set(int $seconds): void
    {
        if (function_exists('set_time_limit')) {
            @set_time_limit($seconds);
        }
    }
}
