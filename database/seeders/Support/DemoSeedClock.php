<?php

namespace Database\Seeders\Support;

use Carbon\Carbon;

/**
 * Deterministic clock for demonstration data.
 *
 * The original Carbon test clock is always restored, including when an Action
 * throws. Demonstration dates never leak into the remaining command or test.
 */
final class DemoSeedClock
{
    /**
     * @template TValue
     *
     * @param  callable(): TValue  $callback
     * @return TValue
     */
    public static function at(string $date, callable $callback): mixed
    {
        $originalNow = Carbon::getTestNow();

        Carbon::setTestNow(self::date($date));

        try {
            return $callback();
        } finally {
            Carbon::setTestNow($originalNow);
        }
    }

    public static function date(string $date): Carbon
    {
        $timezone = config('app.timezone');
        $timezone = is_string($timezone) ? $timezone : 'UTC';

        return Carbon::parse($date, $timezone);
    }
}
