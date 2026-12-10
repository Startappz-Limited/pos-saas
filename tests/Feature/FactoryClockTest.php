<?php

use App\Models\EcommerceOrder;
use App\Models\PurchaseOrder;
use App\Models\StockIntake;
use App\Models\User;
use Illuminate\Support\Carbon;

/*
 * The live-like dataset is built twice and compared (LiveLikeDatasetTest), with Carbon's clock frozen. A factory that
 * hands Faker a relative bound such as '+30 days' makes it read the REAL clock instead, so two builds minutes apart
 * can differ by a day. The factories the dataset uses must take their dates from Carbon's now().
 */

afterEach(fn () => Carbon::setTestNow());

it('draws purchase order dates around the frozen clock, not the real one', function () {
    Carbon::setTestNow('2020-06-15 12:00:00');

    foreach (range(1, 20) as $ignored) {
        $row = PurchaseOrder::factory()->raw(['supplier_id' => 1, 'shop_id' => 1]);
        $order = Carbon::instance($row['order_date']);
        $delivery = Carbon::instance($row['expected_delivery_date']);
        $due = Carbon::instance($row['payment_due_date']);

        expect($order->between('2019-12-15 00:00:00', '2020-06-15 12:00:00'))->toBeTrue()
            ->and($delivery->between($order, '2020-07-15 12:00:00'))->toBeTrue()
            ->and($due->between($order, '2020-09-13 12:00:00'))->toBeTrue();
    }
});

it('draws an online order, a stock intake and a birth date from the frozen clock', function () {
    Carbon::setTestNow('2020-06-15 12:00:00');

    foreach (range(1, 20) as $ignored) {
        $ecommerce = EcommerceOrder::factory()->raw(['shop_id' => 1]);
        expect(Carbon::instance($ecommerce['platform_created_at'])->between('2020-05-16 12:00:00', '2020-06-15 12:00:00'))->toBeTrue();

        $intake = StockIntake::factory()->raw(['shop_id' => 1, 'user_id' => 1]);
        expect(Carbon::instance($intake['intake_date'])->between('2020-05-16 12:00:00', '2020-06-15 12:00:00'))->toBeTrue();

        $user = User::factory()->raw();
        expect(Carbon::parse($user['date_of_birth'])->lte('2002-06-15'))->toBeTrue();
    }
});
