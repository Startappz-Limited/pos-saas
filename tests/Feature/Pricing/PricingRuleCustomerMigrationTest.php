<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * The migration that re-points pricing_rules.customer_id from users to customers (stage 11b, step 2,
 * 2026_11_23_000001): it refuses while a rule names someone who isn't a customer of the rule's own business, and a
 * refusal changes nothing, so it runs again once the rule is fixed.
 */
const RULE_SCOPES_MIGRATION = '2026_11_23_000001_stage_11b_pricing_rule_scopes.php';

beforeEach(function () {
    config(['database.connections.rules_testing' => ['driver' => 'sqlite', 'database' => ':memory:', 'foreign_key_constraints' => true]]);
    DB::purge('rules_testing');
    $default = DB::getDefaultConnection();

    try {
        // Every migration before the re-point.
        $paths = collect(glob(database_path('migrations/*.php')))
            ->filter(fn (string $file): bool => basename($file) < RULE_SCOPES_MIGRATION)
            ->values()->all();
        Artisan::call('migrate', ['--database' => 'rules_testing', '--path' => $paths, '--realpath' => true, '--force' => true]);
    } finally {
        DB::setDefaultConnection($default);
    }

    $this->db = DB::connection('rules_testing');

    foreach ([1, 2] as $business) {
        ruleRow('businesses', ['id' => $business, 'name' => "Business {$business}"]);
        ruleRow('shops', ['id' => $business, 'business_id' => $business, 'name' => "Shop {$business}", 'code' => "S{$business}"]);
    }
    // The rules' old foreign key is to users, so every id a rule names below is also a user.
    foreach ([10, 20, 30] as $user) {
        ruleRow('users', ['id' => $user, 'name' => "User {$user}", 'email' => "user{$user}@example.test", 'password' => 'x']);
    }
    ruleRow('customers', ['id' => 10, 'business_id' => 1, 'shop_id' => 1, 'code' => 'C1', 'name' => 'Customer of business 1']);
    ruleRow('customers', ['id' => 20, 'business_id' => 2, 'shop_id' => 2, 'code' => 'C2', 'name' => 'Customer of business 2']);
    ruleRow('categories', ['id' => 1, 'business_id' => 1, 'name' => 'Cat', 'slug' => 'cat']);
    ruleRow('products', ['id' => 1, 'business_id' => 1, 'name' => 'Soda', 'slug' => 'soda', 'sku' => 'SODA', 'category_id' => 1]);
});

function ruleRow(string $table, array $row): void
{
    $columns = Schema::connection('rules_testing')->getColumnListing($table);
    $row += array_filter([
        'uuid' => in_array('uuid', $columns, true) ? (string) Str::uuid() : null,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    DB::connection('rules_testing')->table($table)->insert($row);
}

function customerRule(int $id, ?int $customerId, array $extra = []): void
{
    ruleRow('pricing_rules', [
        'id' => $id, 'business_id' => 1, 'name' => "Rule {$id}", 'type' => 'customer_specific', 'product_id' => 1,
        'price' => 80, 'customer_id' => $customerId, ...$extra,
    ]);
}

function runRuleScopes(): void
{
    $default = DB::getDefaultConnection();
    DB::setDefaultConnection('rules_testing');

    try {
        (require database_path('migrations/'.RULE_SCOPES_MIGRATION))->up();
    } finally {
        DB::setDefaultConnection($default);
    }
}

/** The table customer_id points at. */
function ruleCustomerTable(): string
{
    return collect(Schema::connection('rules_testing')->getForeignKeys('pricing_rules'))
        ->first(fn (array $key): bool => $key['columns'] === ['customer_id'])['foreign_table'];
}

it('carries rules that name a customer of their own business, and rules that name nobody', function () {
    customerRule(1, 10);
    customerRule(2, null);

    runRuleScopes();

    expect($this->db->table('pricing_rules')->orderBy('id')->pluck('customer_id')->all())->toBe([10, null])
        ->and(ruleCustomerTable())->toBe('customers')
        ->and(Schema::connection('rules_testing')->hasColumns('pricing_rules', ['variation_id', 'unit_id']))->toBeTrue();
});

it('refuses a rule that names nobody\'s customer, or another business\'s, deleted rules included', function (int $customerId, array $extra) {
    customerRule(1, $customerId, $extra);

    expect(fn () => runRuleScopes())->toThrow(RuntimeException::class, '1 pricing rule(s) name');
})->with([
    'a user who is no customer' => [30, []],
    'a customer of another business' => [20, []],
    'a deleted rule' => [30, ['deleted_at' => '2026-11-01 00:00:00']],
]);

it('changes nothing when it refuses, and runs once the rule is fixed', function () {
    customerRule(1, 30);

    expect(fn () => runRuleScopes())->toThrow(RuntimeException::class);
    expect(Schema::connection('rules_testing')->hasColumn('pricing_rules', 'variation_id'))->toBeFalse()
        ->and(Schema::connection('rules_testing')->hasColumn('pricing_rules', 'unit_id'))->toBeFalse()
        ->and(ruleCustomerTable())->toBe('users')
        ->and($this->db->table('pricing_rules')->value('customer_id'))->toBe(30);

    $this->db->table('pricing_rules')->where('id', 1)->update(['customer_id' => 10]);
    runRuleScopes();

    expect(ruleCustomerTable())->toBe('customers')
        ->and(Schema::connection('rules_testing')->hasColumns('pricing_rules', ['variation_id', 'unit_id']))->toBeTrue();
});
