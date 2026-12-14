<?php

use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Sale;
use App\Services\ReportService;
use App\Support\DayFilter;
use App\Support\PageSize;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\TwoBusinesses;

/**
 * Performance guards: no list takes an unbounded page size, and a daily filter never
 * wraps its column in DATE() (which skips the shop/created_at and status/completed_at indexes).
 */
function requestWith(array $query): Request
{
    return Request::create('/list', 'GET', $query);
}

/**
 * The query's SQL with identifier quoting removed, so one assertion holds on SQLite and MySQL.
 */
function sqlWithoutQuotes(Builder $query): string
{
    return str_replace(['"', '`'], '', $query->toSql());
}

it('keeps the requested page size within bounds', function (array $query, int $expected) {
    expect(PageSize::from(requestWith($query), 15))->toBe($expected);
})->with([
    'none asked' => [[], 15],
    'a normal size' => [['per_page' => '25'], 25],
    'the maximum' => [['per_page' => '100'], 100],
    'far too many' => [['per_page' => '100000'], 100],
    'zero' => [['per_page' => '0'], 15],
    'negative' => [['per_page' => '-5'], 15],
    'not a number' => [['per_page' => 'all'], 15],
    'an array' => [['per_page' => ['1', '2']], 15],
]);

it('never lets a default exceed the maximum', function () {
    expect(PageSize::from(requestWith([]), 500, 50))->toBe(50)
        ->and(PageSize::from(requestWith(['per_page' => '75']), 15, 50))->toBe(50);
});

it('keeps a top-N limit within bounds', function () {
    expect(PageSize::limit(requestWith([]), 10))->toBe(10)
        ->and(PageSize::limit(requestWith(['limit' => '5']), 10))->toBe(5)
        ->and(PageSize::limit(requestWith(['limit' => '999999']), 10))->toBe(PageSize::MAX)
        ->and(PageSize::limit(requestWith(['limit' => '-1']), 10))->toBe(10);
});

it('filters a timestamp column to one day with a half-open range and no DATE()', function () {
    $query = DayFilter::within(DB::table('sales'), 'completed_at', '2026-12-10 15:30:00');

    expect(strtolower($query->toSql()))->not->toContain('date(')
        ->and(sqlWithoutQuotes($query))->toContain('completed_at >= ?')->toContain('completed_at < ?')
        ->and(collect($query->getBindings())->map(fn (CarbonImmutable $at): string => $at->format('Y-m-d H:i:s'))->all())
        ->toBe(['2026-12-10 00:00:00', '2026-12-11 00:00:00']);
});

it('filters a DATE column to one day with a range of dates and no DATE()', function () {
    $query = DayFilter::on(DB::table('expenses'), 'expense_date', '2026-12-10 18:00:00');

    expect(strtolower($query->toSql()))->not->toContain('date(')
        ->and(sqlWithoutQuotes($query))->toContain('expense_date >= ?')->toContain('expense_date < ?')
        ->and($query->getBindings())->toBe(['2026-12-10', '2026-12-11']);
});

it('matches no rows for a value that is not a date, as whereDate did', function (mixed $value) {
    expect(DayFilter::within(DB::table('sales'), 'completed_at', $value)->toSql())->toContain('0 = 1')
        ->and(DayFilter::on(DB::table('expenses'), 'expense_date', $value)->toSql())->toContain('0 = 1');
})->with(['garbage' => 'not-a-date', 'empty' => '', 'array' => [['2026-12-10']], 'null' => null]);

it('filters a timestamp column to a span of days with a half-open range and no DATE()', function () {
    $query = DayFilter::withinDays(DB::table('sales'), 'created_at', '2026-12-01 09:00:00', '2026-12-31 23:59:59');

    expect(strtolower($query->toSql()))->not->toContain('date(')
        ->and(sqlWithoutQuotes($query))->toContain('created_at >= ?')->toContain('created_at < ?')
        ->and(collect($query->getBindings())->map(fn (CarbonImmutable $at): string => $at->format('Y-m-d H:i:s'))->all())
        ->toBe(['2026-12-01 00:00:00', '2027-01-01 00:00:00']);
});

it('filters a DATE column to a span of days with a range of dates and no DATE()', function () {
    $query = DayFilter::onDays(DB::table('expenses'), 'expense_date', '2026-12-01', '2026-12-31');

    expect(strtolower($query->toSql()))->not->toContain('date(')
        ->and(sqlWithoutQuotes($query))->toContain('expense_date >= ?')->toContain('expense_date < ?')
        ->and($query->getBindings())->toBe(['2026-12-01', '2027-01-01']);
});

it('matches no rows for a span with an end that is not a date', function (mixed $value) {
    expect(DayFilter::withinDays(DB::table('sales'), 'created_at', '2026-12-01', $value)->toSql())->toContain('0 = 1')
        ->and(DayFilter::onDays(DB::table('expenses'), 'expense_date', $value, '2026-12-31')->toSql())->toContain('0 = 1');
})->with(['garbage' => 'not-a-date', 'empty' => '', 'null' => null]);

it('counts a DATE column\'s last day, which BETWEEN misses where the driver stores a time part', function () {
    $fixture = TwoBusinesses::create();
    $shop = $fixture->a->shops[0];

    $count = app(TenantContext::class)->run($fixture->a->business, function () use ($shop): int {
        $category = ExpenseCategory::factory()->create();
        foreach (['2026-11-30', '2026-12-01', '2026-12-31', '2027-01-01'] as $day) {
            Expense::factory()->create(['shop_id' => $shop->id, 'category_id' => $category->id, 'expense_date' => $day]);
        }

        return DayFilter::onDays(Expense::query()->where('shop_id', $shop->id), 'expense_date', now()->setDate(2026, 12, 1), now()->setDate(2026, 12, 31))
            ->count();
    });

    expect($count)->toBe(2);
});

it('reports a span\'s sales and expenses from its first to its last day, and nothing either side', function () {
    $fixture = TwoBusinesses::create();
    $shop = $fixture->a->shops[0];

    $summary = app(TenantContext::class)->run($fixture->a->business, function () use ($shop): array {
        foreach (['2026-11-30 23:59:59', '2026-12-01 00:00:00', '2026-12-31 23:59:59', '2027-01-01 00:00:00'] as $at) {
            Sale::factory()->create([
                'shop_id' => $shop->id, 'status' => 'completed', 'payment_status' => 'paid',
                'total_amount' => 100, 'total_cost' => 0, 'total_profit' => 100, 'tax_amount' => 0,
                'completed_at' => $at, 'created_at' => $at,
            ]);
        }

        $category = ExpenseCategory::factory()->create();
        foreach (['2026-11-30', '2026-12-01', '2026-12-31', '2027-01-01'] as $day) {
            Expense::factory()->create(['shop_id' => $shop->id, 'category_id' => $category->id, 'expense_date' => $day, 'amount' => 10]);
        }

        return app(ReportService::class)->getDashboardData([
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-31',
            'allowed_shop_ids' => [$shop->id],
        ])['summary'];
    });

    expect($summary['total_transactions'])->toBe(2)
        ->and($summary['total_expenses'])->toBe(2);
});

describe('through the flat API', function () {
    beforeEach(function () {
        $this->fixture = TwoBusinesses::create();
        Sanctum::actingAs($this->fixture->a->owner, ['*']);
        app(TenantContext::class)->forget();
    });

    it('counts a day\'s sales from its first to its last second, and nothing either side', function () {
        $shop = $this->fixture->a->shops[0];

        app(TenantContext::class)->run($this->fixture->a->business, function () use ($shop): void {
            foreach (['2026-12-09 23:59:59', '2026-12-10 00:00:00', '2026-12-10 23:59:59', '2026-12-11 00:00:00'] as $at) {
                Sale::factory()->create([
                    'shop_id' => $shop->id, 'status' => 'completed', 'payment_status' => 'paid',
                    'total_amount' => 100, 'total_cost' => 0, 'total_profit' => 100, 'tax_amount' => 0,
                    'completed_at' => $at, 'created_at' => $at,
                ]);
            }
        });
        app(TenantContext::class)->forget();

        $report = $this->getJson('/api/reports/daily-sales?date=2026-12-10')->assertOk();

        expect((int) $report->json('data.statistics.total_transactions'))->toBe(2)
            ->and($report->json('data.sales'))->toHaveCount(2);
    });

    it('returns no sales rather than failing for an invalid date', function () {
        $this->getJson('/api/reports/daily-sales?date=not-a-date')->assertOk()
            ->assertJsonPath('data.sales', []);
    });

    it('caps the page size of a list however many rows are asked for', function () {
        $this->getJson('/api/customers?per_page=100000')->assertOk()
            ->assertJsonPath('data.per_page', 100);
    });
});
