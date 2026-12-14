<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Database\Query\Builder as BuilderContract;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Throwable;

/**
 * Filters a query to one calendar day without wrapping the column in a function.
 *
 * `whereDate('completed_at', $day)` becomes `DATE(completed_at) = ?`, which cannot use an
 * index on the column, so the `['shop_id','created_at']` and `['status','completed_at']`
 * indexes on the sales tables were skipped for every daily report. These methods compare the
 * raw column instead.
 *
 * A value that isn't a date matches no rows, as `whereDate` did, rather than throwing.
 */
final class DayFilter
{
    /**
     * For a TIMESTAMP/DATETIME column: `column >= start of day AND column < start of next day`.
     * Half-open, so it is exact whatever fractional precision the column has.
     *
     * @template TQuery of BuilderContract|EloquentBuilder|QueryBuilder
     *
     * @param  TQuery  $query
     * @return TQuery
     */
    public static function within(mixed $query, string $column, mixed $day): mixed
    {
        $start = self::parse($day)?->startOfDay();

        if ($start === null) {
            return $query->whereRaw('0 = 1');
        }

        return $query->where($column, '>=', $start)->where($column, '<', $start->addDay());
    }

    /**
     * For a DATE column: `column >= 'Y-m-d' AND column < 'Y-m-d' of the next day`.
     * A range rather than an equality because a model's date cast can store the day with a
     * midnight time part (SQLite does), which an equality on the bare date would miss.
     *
     * @template TQuery of BuilderContract|EloquentBuilder|QueryBuilder
     *
     * @param  TQuery  $query
     * @return TQuery
     */
    public static function on(mixed $query, string $column, mixed $day): mixed
    {
        $date = self::parse($day);

        if ($date === null) {
            return $query->whereRaw('0 = 1');
        }

        return $query->where($column, '>=', $date->toDateString())
            ->where($column, '<', $date->addDay()->toDateString());
    }

    /**
     * For a TIMESTAMP/DATETIME column: every moment from the start of `$from` to the end of `$to`,
     * as `column >= start of $from AND column < start of the day after $to`.
     *
     * @template TQuery of BuilderContract|EloquentBuilder|QueryBuilder
     *
     * @param  TQuery  $query
     * @return TQuery
     */
    public static function withinDays(mixed $query, string $column, mixed $from, mixed $to): mixed
    {
        $start = self::parse($from)?->startOfDay();
        $end = self::parse($to)?->startOfDay();

        if ($start === null || $end === null) {
            return $query->whereRaw('0 = 1');
        }

        return $query->where($column, '>=', $start)->where($column, '<', $end->addDay());
    }

    /**
     * For a DATE column: every day from `$from` to `$to` inclusive, as
     * `column >= 'from' AND column < 'the day after to'`. Half-open for the reason given on
     * {@see self::on()}: `BETWEEN 'from' AND 'to'` misses the last day where the driver stores
     * the date with a midnight time part (SQLite).
     *
     * @template TQuery of BuilderContract|EloquentBuilder|QueryBuilder
     *
     * @param  TQuery  $query
     * @return TQuery
     */
    public static function onDays(mixed $query, string $column, mixed $from, mixed $to): mixed
    {
        $start = self::parse($from);
        $end = self::parse($to);

        if ($start === null || $end === null) {
            return $query->whereRaw('0 = 1');
        }

        return $query->where($column, '>=', $start->toDateString())
            ->where($column, '<', $end->addDay()->toDateString());
    }

    private static function parse(mixed $day): ?CarbonImmutable
    {
        if ($day instanceof CarbonInterface) {
            return CarbonImmutable::instance($day);
        }

        if (! is_string($day) || trim($day) === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($day);
        } catch (Throwable) {
            return null;
        }
    }
}
