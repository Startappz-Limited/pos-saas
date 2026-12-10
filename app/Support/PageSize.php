<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * Reads the page size a list endpoint was asked for and keeps it within bounds.
 *
 * Every list took `per_page` straight from the request, so `?per_page=100000` turned any
 * of them into a full-table dump. The size is clamped, not rejected: a client that asks
 * for too much gets {@see self::MAX} rows and the paginator's own `last_page`, rather than
 * a 422 it may not handle.
 */
final class PageSize
{
    /** The most rows one page of a list may hold. */
    public const MAX = 100;

    /**
     * @param  int  $default  The size used when the request names none, or a value that isn't a positive whole number.
     * @param  int  $max  The largest size allowed for this list.
     */
    public static function from(Request $request, int $default = 15, int $max = self::MAX): int
    {
        return self::bounded($request, 'per_page', $default, $max);
    }

    /**
     * A bound for a "top N" style `limit` parameter.
     *
     * @param  int  $default  The size used when the request names none, or a value that isn't a positive whole number.
     * @param  int  $max  The largest value allowed.
     */
    public static function limit(Request $request, int $default = 10, int $max = self::MAX): int
    {
        return self::bounded($request, 'limit', $default, $max);
    }

    private static function bounded(Request $request, string $key, int $default, int $max): int
    {
        $value = $request->input($key);
        $asked = is_scalar($value) ? $request->integer($key) : 0;

        return $asked < 1 ? min($default, $max) : min($asked, $max);
    }
}
