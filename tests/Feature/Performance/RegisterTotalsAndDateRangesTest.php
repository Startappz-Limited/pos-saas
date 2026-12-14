<?php

use App\Models\CashRegister;
use App\Models\CreditTransaction;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\PurchaseOrder;
use App\Models\Sale;
use App\Models\StockIntake;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\TwoBusinesses;

/**
 * Register session totals are added up in SQL, and every DATE-column range counts its last day
 * on SQLite too (where a date cast stores '2026-12-31 00:00:00', which BETWEEN … '2026-12-31' misses).
 */
beforeEach(function () {
    $this->fixture = TwoBusinesses::create();
    $this->shop = $this->fixture->a->shops[0];
});

it('totals a register session\'s completed sales by payment method in one query', function () {
    $register = app(TenantContext::class)->run($this->fixture->a->business, function (): CashRegister {
        $register = CashRegister::factory()->create(['shop_id' => $this->shop->id]);

        foreach ([['cash', 100.10], ['cash', 0.20], ['card', 50], ['mobile_money', 25.55], ['credit', 10]] as [$method, $amount]) {
            Sale::factory()->create([
                'shop_id' => $this->shop->id, 'register_id' => $register->id, 'status' => 'completed',
                'payment_method' => $method, 'total_amount' => $amount,
            ]);
        }
        Sale::factory()->create([
            'shop_id' => $this->shop->id, 'register_id' => $register->id, 'status' => 'pending',
            'payment_method' => 'cash', 'total_amount' => 999,
        ]);

        DB::enableQueryLog();
        $register->updateSalesTotals();
        $selects = collect(DB::getQueryLog())->filter(fn (array $q): bool => str_starts_with(strtolower($q['query']), 'select'));
        DB::disableQueryLog();

        expect($selects)->toHaveCount(1);

        return $register->fresh();
    });

    expect($register->total_sales)->toBe('185.85')
        ->and($register->total_cash_sales)->toBe('100.30')
        ->and($register->total_card_sales)->toBe('50.00')
        ->and($register->total_mobile_money_sales)->toBe('25.55')
        ->and($register->total_credit_sales)->toBe('10.00')
        ->and($register->total_bank_transfer_sales)->toBe('0.00')
        ->and($register->total_cheque_sales)->toBe('0.00')
        ->and($register->transaction_count)->toBe(5);
});

it('zeroes a register session with no completed sales', function () {
    $register = app(TenantContext::class)->run($this->fixture->a->business, function (): CashRegister {
        $register = CashRegister::factory()->create(['shop_id' => $this->shop->id, 'total_sales' => 50, 'transaction_count' => 3]);
        $register->updateSalesTotals();

        return $register->fresh();
    });

    expect($register->total_sales)->toBe('0.00')
        ->and($register->transaction_count)->toBe(0);
});

it('counts the last day of an expense date range', function () {
    $count = app(TenantContext::class)->run($this->fixture->a->business, function (): int {
        $category = ExpenseCategory::factory()->create();
        foreach (['2026-11-30', '2026-12-01', '2026-12-31', '2027-01-01'] as $day) {
            Expense::factory()->create(['shop_id' => $this->shop->id, 'category_id' => $category->id, 'expense_date' => $day, 'amount' => 10]);
        }

        expect((float) $category->getTotalExpenses('2026-12-01', '2026-12-31'))->toBe(20.0);

        return Expense::query()->forDateRange('2026-12-01', '2026-12-31')->count();
    });

    expect($count)->toBe(2);
});

it('ranges purchase orders and stock intakes by whole days', function () {
    app(TenantContext::class)->run($this->fixture->a->business, function (): void {
        $po = PurchaseOrder::query()->withinDateRange('2026-12-01', '2026-12-31');
        $intake = StockIntake::query()->withinDateRange('2026-12-01', '2026-12-31');

        expect($po->getBindings())->toContain('2026-12-01')->toContain('2027-01-01')
            ->and($intake->getBindings())->toContain('2026-12-01')->toContain('2027-01-01')
            ->and(strtolower($po->toSql()))->not->toContain(' between ');
    });
});

it('keeps the overdue scope\'s OR inside its own group', function () {
    $sql = app(TenantContext::class)->run($this->fixture->a->business, fn (): string => str_replace(['"', '`'], '', CreditTransaction::query()
        ->where('credit_account_id', 1)
        ->overdue()
        ->toSql()));

    expect(strtolower($sql))->toContain('credit_account_id = ? and (is_overdue = ? or (debit > ? and due_date < ?))')
        ->not->toContain('date(');
});
