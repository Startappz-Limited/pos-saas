<?php

namespace App\Models;

use App\Exceptions\BusinessRuleException;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBusiness;
use App\Models\Concerns\BelongsToShop;
use App\Support\DayFilter;
use App\Support\Tenancy\ViewerShop;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class CashRegister extends Model
{
    use Auditable;
    use BelongsToBusiness;
    use BelongsToShop;
    use HasFactory;

    protected $fillable = [
        'business_id',
        'uuid',
        'client_uuid',
        'shop_id',
        'register_id',
        'user_id',
        'register_number',
        'register_date',
        'opening_balance',
        'expense_opening_balance',
        'expense_balance_used',
        'closing_balance',
        'expected_balance',
        'variance',
        'total_sales',
        'total_cash_sales',
        'total_card_sales',
        'total_credit_sales',
        'total_mobile_money_sales',
        'total_bank_transfer_sales',
        'total_cheque_sales',
        'transaction_count',
        'status',
        'opened_at',
        'closed_at',
        'closed_by',
        'opening_notes',
        'closing_notes',
    ];

    protected $casts = [
        'register_date' => 'date',
        'opening_balance' => 'decimal:2',
        'expense_opening_balance' => 'decimal:2',
        'expense_balance_used' => 'decimal:2',
        'closing_balance' => 'decimal:2',
        'expected_balance' => 'decimal:2',
        'variance' => 'decimal:2',
        'total_sales' => 'decimal:2',
        'total_cash_sales' => 'decimal:2',
        'total_card_sales' => 'decimal:2',
        'total_credit_sales' => 'decimal:2',
        'total_mobile_money_sales' => 'decimal:2',
        'total_bank_transfer_sales' => 'decimal:2',
        'total_cheque_sales' => 'decimal:2',
        'opened_at' => 'datetime',
        'closed_at' => 'datetime',
    ];

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($model) {
            // A session always runs on a register: the shop's default one
            // unless the caller names another (stage 1b, decision 4.8).
            if (empty($model->register_id) && ! empty($model->shop_id)) {
                $model->register_id = Register::defaultFor((int) $model->shop_id)->id;
            }

            if (empty($model->uuid)) {
                $model->uuid = (string) Str::uuid();
            }
            if (empty($model->opened_at)) {
                $model->opened_at = now();
            }
        });
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    // Relationships
    /**
     * The till this session runs on.
     */
    public function register(): BelongsTo
    {
        return $this->belongsTo(Register::class);
    }

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function closedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    public function sales(): HasMany
    {
        return $this->hasMany(Sale::class, 'register_id');
    }

    public function expenses(): HasMany
    {
        return $this->hasMany(Expense::class);
    }

    public function getRemainingExpenseBalance(): float
    {
        return (float) $this->expense_opening_balance - (float) $this->expense_balance_used;
    }

    // Scopes
    public function scopeOpen($query)
    {
        return $query->where('status', 'open');
    }

    public function scopeClosed($query)
    {
        return $query->where('status', 'closed');
    }

    public function scopeForDate($query, $date)
    {
        return DayFilter::on($query, 'register_date', $date);
    }

    public function scopeForShop($query, $shopId)
    {
        return $query->where('shop_id', $shopId);
    }

    // Methods
    public function isOpen(): bool
    {
        return $this->status === 'open';
    }

    public function isClosed(): bool
    {
        return $this->status === 'closed';
    }

    /**
     * Cash taken out of the session (stage 10, step 4): void refunds, refunds
     * owed paid later, petty cash.
     */
    public function payouts(): HasMany
    {
        return $this->hasMany(CashPayout::class, 'cash_register_id');
    }

    /**
     * Opening balance and cash sales, less the session's payouts (stage 10,
     * step 4).
     */
    public function calculateExpectedBalance(): float
    {
        return round((float) $this->opening_balance + (float) $this->total_cash_sales - (float) $this->payouts()->sum('amount'), 2);
    }

    public function calculateVariance(): float
    {
        if ($this->closing_balance === null) {
            return 0;
        }

        return $this->closing_balance - $this->calculateExpectedBalance();
    }

    public function updateSalesTotals(): void
    {
        $byMethod = [
            'total_cash_sales' => 'cash',
            'total_card_sales' => 'card',
            'total_credit_sales' => 'credit',
            'total_mobile_money_sales' => 'mobile_money',
            'total_bank_transfer_sales' => 'bank_transfer',
            'total_cheque_sales' => 'cheque',
        ];

        // One aggregate query instead of loading every sale of the session into PHP;
        // SQL also adds the decimals exactly, where a float sum could drift.
        $query = $this->sales()->toBase()
            ->where('status', 'completed')
            ->selectRaw('COUNT(*) as transaction_count')
            ->selectRaw('COALESCE(SUM(total_amount), 0) as total_sales');

        foreach ($byMethod as $column => $method) {
            $query->selectRaw("COALESCE(SUM(CASE WHEN payment_method = ? THEN total_amount ELSE 0 END), 0) as {$column}", [$method]);
        }

        $totals = (array) $query->first();
        $totals['transaction_count'] = (int) $totals['transaction_count'];

        $this->update(array_intersect_key($totals, array_flip(['total_sales', 'transaction_count', ...array_keys($byMethod)])));
    }

    /**
     * Today's open session on a register: the given one, else the shop's
     * default register, which is where legacy calls land (stage 1b, 4.8).
     */
    public static function getActiveRegister($shopId = null, ?int $registerId = null): ?self
    {
        $shopId = $shopId ?? ViewerShop::id();
        if ($shopId === null) {
            return null;
        }
        $registerId ??= Register::defaultFor((int) $shopId)->id;

        return self::where('shop_id', $shopId)
            ->where('register_id', $registerId)
            ->where('status', 'open')
            ->tap(fn ($query) => DayFilter::on($query, 'register_date', today()))
            ->first();
    }

    /**
     * Open a new register for today
     */
    public static function openRegister($shopId = null, $openingBalance = 0, $notes = null, $expenseOpeningBalance = 0, ?int $registerId = null): self
    {
        // Never a session without a shop: that wrote shop 0 and failed (hotfix fix/api-authz).
        $shopId = $shopId ?? ViewerShop::id() ?? throw new BusinessRuleException(ViewerShop::message());
        $userId = auth()->id();
        $registerId ??= Register::defaultFor((int) $shopId)->id;

        // Close any sessions left open on this register from previous days
        self::where('shop_id', $shopId)
            ->where('register_id', $registerId)
            ->where('status', 'open')
            ->where('register_date', '<', today())
            ->each(fn ($register) => $register->closeRegister());

        $registerNumber = 'REG-'.strtoupper(Str::random(6));

        return self::create([
            'shop_id' => $shopId,
            'register_id' => $registerId,
            'user_id' => $userId,
            'register_number' => $registerNumber,
            'register_date' => today(),
            'opening_balance' => $openingBalance,
            'expense_opening_balance' => $expenseOpeningBalance,
            'status' => 'open',
            'opened_at' => now(),
            'opening_notes' => $notes,
        ]);
    }

    /**
     * Close this register
     */
    public function closeRegister($closingBalance = null, $notes = null): bool
    {
        if ($this->isClosed()) {
            return false;
        }

        $this->updateSalesTotals();

        $expectedBalance = $this->calculateExpectedBalance();
        $actualClosingBalance = $closingBalance ?? $expectedBalance;

        $this->update([
            'closing_balance' => $actualClosingBalance,
            'expected_balance' => $expectedBalance,
            'variance' => $actualClosingBalance - $expectedBalance,
            'status' => 'closed',
            'closed_at' => now(),
            'closed_by' => auth()->id(),
            'closing_notes' => $notes,
        ]);

        return true;
    }
}
