---
name: pos-domain-rules
description: The business rules of this POS system as the code actually implements them — sale and payment lifecycles, how stock is really mutated, how COGS is captured, per-line shop attribution, the return/refund unwind, customer credit accounts, cash-register reconciliation, and pricing resolution. Also maps which named services and models are empty stubs. Use before changing anything touching sales, stock, cost, returns, refunds, credit, registers, expenses, pricing, or reports — and whenever you need to know where a business rule actually lives.
---

# POS Domain Rules (as implemented)

This is the knowledge that is hardest to recover from the code and most expensive to get wrong. Every
claim here was verified against the source; where the code contradicts `CLAUDE.md` or `.ai/general`,
**the code is documented and the contradiction is called out.**

Read this before touching money, stock, or cost. Pair it with
[laravel-database](../laravel-database/SKILL.md) for schema work and
[laravel-performance](../laravel-performance/SKILL.md) for report queries.

## 🔴 First: many named classes are empty stubs

Do **not** assume a class does what its name suggests. `CLAUDE.md` and the architecture docs name
services that contain no code. Verified empty (`class X { }`):

**Services (9):** `SaleService`, `PaymentService`, `CustomerService`, `ExpenseService`,
`ExpenseCategoryService`, `NotificationService`, `DashboardService`, `CostingService`, `AuditService`.

**Models (~20):** `CostLayer`, `CostAllocation`, `SaleItemStockAllocation`, `Payment`, `CreditPayment`,
`CreditLimitRequest`, `OverdueNotice`, `AuditLog`, `AlertRule`, `AlertRecipient`, `NotificationLog`,
`NotificationPreference`, `ExpenseReceipt`, `ExpenseApprovalHistory`, `CampaignMetric`,
`CampaignExpense`, `CampaignConversion`, `DashboardWidget`, `SavedReport`, `ReportExport`,
`ShopPaymentMethod`.

**Controllers (4) — with 26 registered routes that throw at runtime:** `AlertController` (13 routes),
`PaymentController` (6), `AuditLogController` (4), `CostLayerController` (3).

Consequences for your work:
- **Sale creation logic lives inline in the controllers**, not in `SaleService`. The real implementations
  are [SaleController](../../../app/Http/Controllers/SaleController.php) (878 lines) and its API twin
  [Api/SaleController](../../../app/Http/Controllers/Api/SaleController.php), which must stay in sync.
- Before "following the existing service pattern" for sales/payments/expenses, check whether the service
  has a body. Grep the real call path instead of trusting the name.
- Don't fill in a stub mid-task as a side effect. If logic belongs in a service, say so and get agreement
  — quietly moving a sale path is a large behavioural change.

## Sale lifecycle

`SaleStatus`: `draft` → `pending` → `completed` → (`voided` | `refunded`).
`PaymentStatus`: `unpaid` → `partial` → `paid` → `refunded`. Both are separate axes — a `completed` sale
can be `unpaid` (that is what credit sales are).

`SaleType` and `CustomerType` drive wholesale vs retail behaviour, including which price applies and how
reports segment revenue (`ReportService` computes wholesale and retail summaries from the same filtered
base query).

Guardrails already encoded in policy, not schema: `SalePolicy::update()` restricts edits to a time window
after creation, and deletion is admin-only. Preserve those when adding sale mutations.

**Voids and deletes (stage 10):**
- **Only `sales.void` voids** (the owner by default), inside the business's void window (`VoidWindow`:
  `session` by default, `end_of_day`, minutes or `none`, in the shop's timezone); past it 422
  `void_window_closed`; a sale with a return that isn't rejected can't be voided (422 `sale_has_returns`).
  Someone without `sales.void` requests a void (`SaleVoidRequest`, valid 48 hours).
- **A void releases stock** (`StockLedger::release()` per line, `SALE_VOID`) and hands the money back
  (`VoidSale` → `VoidRefunds`): cash the sale's own open session counted leaves it by recalculation; other
  cash comes out of the voider's own open session (a till's void: the till's session at that time), else it
  is a refund owed; card, M-Pesa, bank transfer and cheque are refunds owed; credit never; money taken
  through an online store is never a POS refund owed. A closed session is never recalculated.
- **Completed sales can't be deleted**; a draft or pending sale with no payments is deleted by the owner:
  its lines are released (`SALE_DELETE`) and the sale is soft-deleted (row, lines and number kept).
- An online order cancelled before dispatch voids its sale automatically (`StoreCancellations`).

## How stock is mutated (since SaaS stage 1b)

Stock lives **per shop and per variation** in `shop_variation` (`(shop_id, variation_id)`); every product
has a hidden default variation. The old `products.stock_quantity`, `product_variations.stock_quantity`
and `shop_product.stock_quantity` columns are **gone**: `stock_quantity` on Product and ProductVariation is
a computed attribute (`HasShopStock`) — the shop the request names, else the viewer's accessible shops —
and setting it moves the product's own shop to that figure through the ledger.

**One service changes stock: `App\Services\Stock\StockLedger`.** It locks the `shop_variation` row,
changes it by a delta, writes a `StockMovement`, and creates or consumes FIFO cost layers.

| Operation | Ledger call |
|---|---|
| Sale (all four paths) | `sellItem($saleItem, $variation)` per line, then `recostSale($saleId)` |
| Customer return, restockable items | `receive()` at the sold `unit_cost` (`ReturnService::receiveReturn`) |
| Stock intake | `receive()` at the PO line cost, else `fallbackCost()` |
| Stock adjustment | `StockAdjustmentService` → ledger; refuses to go negative |
| Purchase return to supplier | `consume()` preferring the intake's layer |
| E-commerce sync, product edits | `setLevel()` |

Never write a second stock-mutation path, and never update `shop_variation.stock_quantity` directly. Sales
made **before** stage 1b have no `StockMovement` rows, so the ledger is complete only from the cut-over.

## How COGS is captured — FIFO per shop and variation

- Intake, restocked returns, upward adjustments and opening stock create **cost layers**
  (`cost_layers`); consumption takes the oldest layer first and records `cost_allocations`.
- A sale line's cost is the sum of its allocations; `sale_items.unit_cost` is that over the quantity, and
  `total_profit = total_amount − tax_amount − total_cost`.
- **Below zero** (offline sales are always accepted): the shortfall is allocated **provisionally** at
  `fallbackCost()` and re-costed when stock arrives, which updates the sale's cost and profit.
- A layer with unknown cost (NULL) costs 0 until a purchase cost is entered; `sales:recompute-profit`
  then fills the allocation and the rest of that layer. See [docs/purchase-costs.md](../../../docs/purchase-costs.md).
- `CostingService`, the `CostingMethod` enum and `sale_item_stock_allocations` remain **unused**.
- Design and settled cases: [docs/saas/fifo-analysis.md](../../../docs/saas/fifo-analysis.md).

## 🔴 Per-line shop attribution: the selling shop (stage 10, step 1a)

Every line of a sale takes its stock from, and is attributed to, **the shop that sold it**: `sale_items.shop_id`
is the sale's shop on every path (web POS, flat API, till push, online orders, abandoned carts), never the
product's `shop_id` (which only says where the product was first stocked). Revenue and profit by shop still
aggregate from `sale_items` (`ReportService::getSalesByShopFromItems()`), which now holds the selling shop.
Locked in by [tests/Feature/Stock/SellingShopTest.php](../../../tests/Feature/Stock/SellingShopTest.php) and
[tests/Feature/SalePerShopAttributionTest.php](../../../tests/Feature/SalePerShopAttributionTest.php).

Rules:
- When you add a sale line anywhere, set `sale_items.shop_id` to the sale's (selling) shop.
- A sale below zero is recorded and flagged (`negative_stock` on the till sync review).
- A product that doesn't track stock (`track_stock = false`) moves no stock and is costed at its cost.

## Returns and refunds

`ReturnStatus`: `pending` → `approved` | `rejected` → `received` → `inspected` → `completed`.
A `Refund` is a **separate record** with its own `pending` → processed step
(`ReturnService::createRefund()` then `processRefund()`), so a return being approved is not the same as
money having moved.

Money rules, from `ReturnService`:
- `refund_amount = max(0, total_amount − restocking_fee)` — the floor at zero is deliberate; a restocking
  fee larger than the line total must never produce a negative refund.
- `createRefund()` throws unless the return is in a refund-eligible status; `processRefund()` throws
  unless the refund is still pending. Keep both guards.
- Stock is **not** restored (see above).

Purchase returns (to suppliers) are a different flow with their own enums
(`PurchaseReturnStatus`, `PurchaseReturnReason`) and they *do* record stock movements.

## Customer credit accounts

`CreditAccount` denormalises three money columns: `credit_limit`, `current_balance`, `available_credit`,
all `decimal(10,2)`. `available_credit` is **derived** — recalculated via
`$creditAccount->calculateAvailableCredit()` in the model's save path. Never set it by hand; change
`credit_limit` or `current_balance` and let it recompute, or the three fall out of sync.

`CreditTransactionType` is the full vocabulary of balance movements: `purchase`, `payment`,
`adjustment_credit`, `adjustment_debit`, `refund`, `write_off`, `opening_balance`. Every balance change
should be expressible as one of these — if you find yourself needing a new kind of movement, add an enum
case rather than an untyped adjustment.

`CreditAccountService` handles limits, suspension/reactivation, aging (`getAgingReport()`), overdue
detection, and `syncCustomerCredit()`. Note `CreditPayment`, `CreditLimitRequest`, and `OverdueNotice`
models are **stubs**, so features implied by those tables aren't wired.

A credit sale is a `completed` sale with `payment_status` of `unpaid`/`partial` — the two axes again.

## Cash register reconciliation

Despite its name, `CashRegister` (`cash_registers`) is a **cash session**. Since SaaS stage 1b every
session runs on a `Register` (a till; `cash_registers.register_id`), and every shop has a default register
`R1` created with the shop. `openRegister()`/`getActiveRegister()` take a register and default to `R1`,
so the legacy calls land there. A till numbers its invoices in its register's series
(`InvoiceNumberService::next($shop, $session->register_id)`); everything the server numbers takes the shop's
web series (`nextWeb()`, `INV-{shop}-W-{year}-{n}`, stage 10). Never parse an invoice number.

`CashRegister` carries `opening_balance`, `closing_balance`, `expected_balance`, `variance`, plus
`closing_notes`, and has both `sales()` and `expenses()` relations. Expenses can be **paid out of the
drawer**, which is why `getRemainingExpenseBalance()` exists and why reconciliation is not simply
`opening + sales`.

Rules:
- `variance = closing_balance − expected_balance`. A non-zero variance is a business signal, never
  something to silently correct.
- Expenses settled from the register must be included when deriving `expected_balance` — the existing
  `ExpenseSettleFromRegisterTest` and `CashRegisterExpenseOpeningBalanceTest` encode this; read them
  before changing register maths.
- Close operations are throttled (`throttle:5,1`) and policy-gated. A register should not be closable
  twice.
- **Payouts (stage 10):** cash taken out of a session is a `CashPayout` (a void's cash, a refund owed paid
  later, petty cash by `cash-registers.payout` with a reason); `calculateExpectedBalance()` subtracts them.
  A payout for an offline void that synced after its session closed stays in that session, whose expected
  balance and variance are recalculated with an audit note and flagged to the owners.
- ⚠️ Payments collected after the sale (`sale_payments`) carry no session, so collected cash never appears in
  a drawer's expected cash (noted for stage 14).

## Pricing resolution (stage 11b)

`App\Support\Pricing\PriceResolver::quote($shop, $customer, $lines, $at)` is the single entry point for "what does
this cost": it prices a whole cart, because quantity breaks sum across lines. (`PricingService::getBestPriceForProduct()`
had no caller and is gone.) Per line:

1. **The unit's price** (`UnitPrice::exact()`): the shop's `shop_unit_prices` row for that unit, else the unit's own
   price, else the base unit's price x factor. A wholesale customer (`customer_type = wholesale`) takes
   `wholesale_price` at whichever level has one, else that level's selling price. A shop-price row with both prices
   NULL is a cleared override (kept so tills see the change; shop prices have no sync deletion).
2. **The best rule** that applies at `$at` (active, in its dates, for the named customer or none, the rule's variation
   and unit when it names them): its price is **per base unit**, after its percentage and amount discounts, x the
   line's factor. Thresholds (`min_quantity`/`max_quantity`, whole base units) count the sum of `base_quantity` over
   the sale's lines **of the line's own variation** (of the rule's unit only, for a unit-scoped rule): a crate and 3
   bottles are 27; 12 red and 12 blue are not 24.
3. **The lower of the two.** A rule never raises a price. All bcmath, money strings to the cent.

Where it is used: the web POS (`POST /pos/quote` after each cart change), the server's price check on every recorded
sale (`CheckSalePrices`), the flat API's product responses (`SingleUnitPrices`: a simple product's `selling_price` is
its single-unit quote at the request's shop), the online stores (`UnitPrice::storePrice()`: the base unit's shop price,
no rules) and the pricing rule's page (`RulePreview`). **Never price from `products.selling_price` directly.**

- **Base units carry the variation's prices.** Editing a simple product's price copies it to its default variation, and
  a variation's price change moves its base unit (`Product`/`ProductVariation` `updated` hooks). Without that the quote
  would keep selling at the old price. `catalogue:sync-base-prices` (dry run; `--apply`) repairs products repriced
  before stage 11b.
- **The price check** (`CheckSalePrices` + `PriceAssessment`), on the web POS, the flat API (`RecordSale`) and the
  push, judged at the sale's completion time (a push's `recorded_at`): a line is short only when its charged total is
  more than **KES 0.01** under its expected total (one cent per line, whatever the quantity). Every line records
  `expected_unit_price`, and `price_overridden_by` / `override_approved_at` when a lower price was allowed.
  - **Online** (web POS, flat API): a short line needs `sales.override-price` (the seller's, or a named approver's),
    else it is refused before anything is written (flat API: `{success: false, message}`, no code).
  - **Push**: never refused for price. A short line is recorded as charged and put on the sync review as
    `price_mismatch` (`kind = line`): open, unless the named approver holds `sales.override-price` (then resolved
    "authorised override"). An app that names no approver gets its lower prices flagged. Online-store orders and
    abandoned carts are priced by the store and aren't checked.
- **Discount limits:** `roles.max_discount_percent` (NULL: no limit); a person's limit is the highest of their roles'
  in the business (no role: 0%). Templates: cashier, clerk, accountant 0%; manager and owner NULL. Above the limit
  needs a `sales.override-price` holder's approval (`sales.discount_approved_by`); online it is refused, on a push it
  is `price_mismatch` with `kind = discount`.
- **`/api/v1` has no sale endpoint**: tills record every sale through the push, so the `ApiErrorCode` cases
  `price_below_expected` and `discount_above_limit` exist for an online v1 sale endpoint that hasn't been built.

## Units, quantities and batches (stage 11)

- **Base units.** Every variation has exactly one base unit (`product_units`, `is_base`, factor 1). Stock, costs and
  `base_quantity` are in base units; a sale line's `quantity` is in its unit, and `base_quantity` is `quantity x factor`
  unless the till sends its own figure (which then wins; a mismatch is recorded as `unit_factor_mismatch`).
- **Quantities are decimal strings** (scale 3) inside the server. The APIs turn them into numbers only through
  `App\Support\Quantities\Encode` (`flat`, `pullWhole`, `exact`); the flat API's quantity keys go through
  `EncodeFlatQuantities`. Purchase-order quantities are `decimal(15,2)` and stay strings.
- **Expiry.** A batch is expired from the start of the day after its `expiry_date`, in the shop's local day
  (`Expiry`). A sale never takes an expired batch; the shortfall follows the overselling rule and is flagged
  `expired_stock`. `stock:touch-expiring` touches the stock row of each batch that expired since the shop's last run,
  so tills and stores pull it again.
- **Consumption.** `fifo` (default) or `fefo` per business (`settings.stock.consumption`); a decrease line may name the
  batch it takes (`cost_layer_id`).
- **Costs of adjustments.** An increase is received at the cost entered, and only someone holding `products.set-cost`
  may enter one; without a cost it is received at an unknown cost.
- **Barcodes.** A unit's barcode is unique per business among live units. A product barcode on a product with real
  variations waits in `unassigned_barcodes` until assigned; nothing sends it until then.
- **Copy and verify (release 1 of step 7).** `catalogue:copy-to-units` (dry run unless `--apply`) and
  `catalogue:verify-units` (read-only). The old columns are dropped only in release 2, after verify passes.

## Low stock, alerts and snapshots (stage 11c)

- **One low-stock definition.** `App\Services\Stock\LowStockQuery` judges a shop's variations: sellable stock (expired and
  quarantined batches excluded), in base units, against the shop's reorder level before the product's. The report
  (Stock → Low stock), the product list, the dashboard, the alerts and both low-stock API routes all read it.
- **Alerts clear themselves.** `CheckLowStockLevels` resolves an open low-stock alert as `stock_recovered` (no user) when
  its item is back above its level; a new one opens if it drops again. `CheckShopLowStockJob` re-judges a shop, queued
  by the expiry touch and by any stock change that crosses a reorder level, unique per shop while waiting. A system run
  records `source = system` and no `created_by`.
- **Expiring stock alerts.** `SyncExpiringStockAlerts` keeps one alert per batch, keyed `expiring:{shop}:{batch}` in its
  data: STOCK_EXPIRING inside the business's window (`settings.stock.expiring_alert_days`, 30 by default), STOCK_EXPIRED
  once it has expired, cleared when the batch has no stock left.
- **Snapshots.** `inventory_snapshots` are per shop, variation and day, and always name their variation; the unique key
  is (shop, variation, date, kind). `kind`: daily, month_end, manual. `source`: on_time, rebuilt, late. `stock:snapshot`
  (every 15 minutes) takes every day since a shop's last run, each as it stood at its local midnight
  (`CreateInventorySnapshot::execute(..., at:)`). `stock:prune-snapshots` (daily) deletes daily snapshots older than 13
  months; month-end and manual ones are kept.
- **Rebuilding a day.** A past day's stock is the current stock with every later movement undone (`quantity_before` /
  `quantity_after`); its value is each batch that existed then, with consumption after midnight added back, restores
  after midnight of earlier consumption taken off, and quarantine releases after midnight added back. Consumption counts
  by when it settled (`settled_at`), not when it was allocated. Every change to a batch names it on the movement
  (`stock_movements.layers`); a release names the consumption time of each allocation it restores, and a quarantine
  release is a movement of no stock (`StockMovementType::QUARANTINE_RELEASE`). A day the ledger can't reconcile
  (a later addition with no batch record, or batches that don't sum to the stock) takes the current figures, marked
  `late`, and so does a day before the business's ledger began (`stock:ledger-start` records it; without it, the first
  batch's time).
- **Never write a batch's remaining quantity without a movement.** The rebuild relies on it: a change that moves stock
  or batches must record its layers on the movement that goes with it.

## Money and quantity invariants

- Money is `decimal(10,2)` everywhere. Never store money in a float column, and be careful comparing
  decimals returned as strings.
- Stock quantities are **integers**. No fractional stock.
- Multi-step writes (sale + items + payments + register entries) belong in **one** `DB::transaction`.
  The existing controllers do this inline with `DB::beginTransaction()` / commit / rollback — match the
  sibling.
- Derived totals (`total_cost`, `total_profit`, `profit_margin`, `available_credit`) are persisted. If you
  change an input, recompute the derived value in the same transaction.

## When you touch any of this

1. Grep the real call path before trusting a class name — the stub list above is long.
2. Ask which axis you're changing: sale status, payment status, stock, cost, or attribution. They move
   independently.
3. Mirror the change into the web ↔ API twin (mandatory — see [laravel-api](../laravel-api/SKILL.md)).
4. Write the test that pins the invariant, not just the happy path: resulting stock, resulting totals,
   resulting per-shop attribution. See [laravel-testing](../laravel-testing/SKILL.md).
5. If a fix would change historical numbers (restocking returns, real FIFO costing, re-attributing past
   sales), stop and flag it — that's a data-migration decision, not a code change.
