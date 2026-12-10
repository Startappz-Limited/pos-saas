## Stage 11b: prices and discounts

Stage file: [docs/saas/stages/11b-prices-and-discounts.md](../saas/stages/11b-prices-and-discounts.md). Progress and
evidence: [docs/saas/PROGRESS.md](../saas/PROGRESS.md#stage-11b-prices-and-discounts).

Before this stage:
- the till, the web POS, the flat API and the online stores each worked out a price their own way;
- a quantity break counted one line only, could raise a price, and couldn't be limited to a unit or a variation;
- the server stored whatever price a sale carried, so a cashier could sell below the price list unnoticed;
- any discount was accepted, whoever gave it.

This PR gives every price one source, `PriceResolver::quote()`. The server checks each sale it records against that
quote, and discounts are limited by role.

### What changes

**One price, from one place (part 1).**
- `quote()` takes the unit's price (the shop's price for the unit, else the unit's own, else base × factor), applies
  the best quantity-break rule, and keeps the lower of the two. A rule never raises a price. All arithmetic is bcmath.
- `POST /pos/quote` prices a whole cart; the web POS takes its prices from the answer.
- Flat API `GET /api/products` and `/api/products/{product}` send a simple product's single-unit quote as its
  `selling_price`, one quote per page.
- WooCommerce and Shopify publish the base unit's shop price.
- On the product's units page, the owner sets shop prices per unit with a shop picker. Clearing a price keeps the
  row with no prices, so tills see the change (shop prices have no sync deletion).

**Quantity breaks in base units (part 2).**
- Rules can name a variation and a unit.
- Thresholds count base quantity across the sale's lines of the same variation.
- Customer-specific rules now name a `Customer`, not a staff `User`. `pricing-rules:check-customers` (read-only) lists
  any rule that doesn't, and the migration refuses to run while one exists.
- The pricing-rule create, edit and show pages are built; they were 13-line placeholders before. The variation and
  unit choices follow the product, and both must belong to it.
- A rule's page previews what the till charges for each unit the rule covers (`RulePreview`).

**The server checks every price it records (part 3).**
- `CheckSalePrices` compares each line with its quote, with one cent of tolerance per line.
- **Online** (web POS, flat API): a short line needs `sales.override-price`, or the sale is refused before anything
  is written.
- **Pushes:** a short line is never refused. It is recorded as charged and put on the sync review as
  `price_mismatch`. The review is resolved automatically when the named approver held the permission.
- Lines record `expected_unit_price`, `price_overridden_by` and `override_approved_at`.

**Discount limits (part 4).**
- `roles.max_discount_percent` (NULL means no limit) is set by the owner on the role screen, and the change is
  audited.
- Templates: cashier, inventory clerk, accountant and customer 0%; manager and owner no limit.
- A discount above the seller's limit needs an approver holding `sales.override-price`; the sale records
  `discount_approved_by`. Online it is refused without one; a push is flagged.

**Offline approvals (part 5, server side).** Push lines carry the approver's uuid and the approval time. A push that
names no approver (every app older than this stage) has its lower prices flagged, never refused.

**Sync contract (part 6).** The pull gains the `unit_prices` entity, and `pricing_rules` gain `variation_uuid`,
`unit_uuid` and the customer's uuid. Every change is an addition; the flat API and `/api/v1` contract tests pass
unchanged.

**A bug found on the way: repriced products sold at their old price.**
- The product form wrote `products.selling_price` only, but the quote reads the base unit, whose price was copied
  once, at creation.
- Model hooks now move a simple product's price change to its default variation, and a variation's to its base unit.
- `catalogue:sync-base-prices` repairs products repriced before this fix. It is a dry run unless given `--apply`, and
  running it again changes nothing.

### UI flow (browser run, 10 December 2026)

Run in Chromium (1280×720) against the local `pos_saas_demo_testing` database, never UAT. Five flows, all passing on
the final run, with an assertion at each step (not only a screenshot). Files to drag into the PR are in
`storage/app/pr-evidence/feat-prices-and-discounts/` (gitignored; `11-12-pos-till.webm` is the recording of the till).

| Step | Role / shop | Screenshot |
|---|---|---|
| 1. Create a product (name, shop, category, price) | Owner | `01-product-form.png`, `02-product-created.png` |
| 2. Units page: set the base unit's price at Westlands, save, see it kept | Owner | `03-shop-price-filled.png`, `04-shop-price-saved.png` |
| 3. New pricing rule: empty price is refused; the server's errors show under the fields | Owner | `05-rule-form-invalid.png`, `06-rule-form-server-errors.png` |
| 4. The saved rule's page previews what the till charges per unit | Owner | `07-rule-created-with-preview.png` |
| 5. Role screen: a 150% discount limit is refused, 5% is saved and shows again | Owner | `08-discount-limit-refused.png`, `09-discount-limit-saved.png` |
| 6. A cashier can't open the role screen or the rule form (403) | Cashier, Westlands | `10-cashier-roles-403.png` |
| 7. Web POS: the cart takes the shop price (70.00); at 3 units it takes the break price (3 × 60.00 = 180.00); `POST /pos/quote` answers 200 | Manager, Westlands | `11-pos-shop-price.png`, `12-pos-break-price.png` |

Found and fixed while running it:
- The units page and the pricing-rule page each printed their own success banner on top of the layout's, so every
  save showed the message twice. The page copies are removed; the layout's `flash-messages` partial covers success,
  error and validation messages.

Found and not fixed (data, not this branch's code):
- **`POST /pos/quote` answers 500 for a variation with no base unit** (`UnitPrice::exact()` gets `null`). The demo
  database had none: `catalogue:copy-to-units` (the stage 11a backfill) had not been run on it. The till falls back to
  the product's own price, so quantity breaks and shop prices silently don't apply until the backfill is run. It was run
  for business 1 (`--apply`, after a snapshot) before the POS step. Worth a guard in `quote()`, or a check in the rollout
  that `catalogue:verify-units` is clean before this stage ships.
- Every business in the demo database was read-only (trials ended in November). Business 1's trial end was moved
  forward for the run and put back after.

Not covered by the browser run: the discount-approval and price-override prompts at the till (covered by
`SalePriceCheckTest`), and a completed sale.

### Decisions where the stage text and the build differ

- **No `/api/v1` sale endpoint exists:** every till sale arrives through the sync push. The online refusals apply to
  the web POS and the flat API only. Whether to add an online v1 sale endpoint is **still open**. The two
  `ApiErrorCode` cases are kept for it.
- **The discount check is a limit check** (decided 1 December 2026). Each line is checked against its quote, and the
  discount against the seller's limit. This is stricter than comparing the total after discount: a line charged
  above its quote can't make room for a discount.
- **The approver's permission is checked when the sale arrives**, not at `override_approved_at` (decided 1 December
  2026). No permission history is kept, and the approval time comes from the till's clock. The till checks its own
  staff list at approval time.
- A person with no role has a 0% discount limit.

### Schema (two additive migrations, `2026_11_23_000001` and `_000002`)

| Change | Existing data |
|---|---|
| `pricing_rules.variation_id`, `unit_id` (nullable) | NULL keeps today's meaning: every variation, any unit |
| `pricing_rules.customer_id` re-pointed from `users` to `customers` | Checked first; the migration refuses while a rule names a non-customer |
| `sale_items.expected_unit_price`, `price_overridden_by`, `override_approved_at` (nullable) | Past lines weren't checked: NULL |
| `sales.discount_approved_by`, `sales.override_approved_at` (nullable) | NULL |
| `roles.max_discount_percent` (`decimal(5,2)`, nullable) | Templates seeded; business copies take them through `permissions:sync` |
| Permission `sales.override-price` | Owner and manager, through `permissions:sync` |

### Rollout (from the stage file; the rehearsal comes first)

1. Take a UAT snapshot (`php artisan db:snapshot`) and restore it into `rehearsal_testing`.
2. For every business, run `php artisan pricing-rules:check-customers --business=<id>` (none expected). Then run
   `php artisan catalogue:sync-base-prices --business=<id>` as a dry run, and with `--apply` once the list is right.
3. Run `php artisan migrate`, **then** `php artisan permissions:sync` (never the reverse). Check that a manager copy
   holds `sales.override-price` and that a cashier copy has a 0% limit.
4. Tell owners about the cashier's 0% discount limit before tills update.

### Verification

| Check | Result |
|---|---|
| `vendor/bin/pint --test --diff=origin/main` | pass |
| SQLite full suite (`php artisan test --compact`) | pass: 2800 passed, 62 skipped, 4 todos |
| MySQL 8 full suite (`phpunit.mysql.local.xml`) | 2811 passed, 50 skipped, 4 todos, **1 failed**: `LiveLikeDatasetTest` "building on MySQL" (`purchase_orders` `expected_delivery_date` differed by a day between two builds). Run alone it passes (2 tests, 49 assertions). `PurchaseOrderFactory` draws the date up to `'+30 days'` from the real clock, so two builds minutes apart can differ; nothing on this branch touches it. A flaky test, not a regression |
| Browser run (5 flows, Chromium) | pass on the final run; see "UI flow". Two earlier runs failed on my own test mistakes and a read-only business, not on the app |
| `mobile:contract-diff` | not run: the Flutter app isn't on this machine. `routes/api.php` is unchanged by this branch |

Main new tests:
- `PriceResolverTest`, `SalePriceCheckTest`, `DiscountLimitRoleTest`;
- `ShopUnitPricesTest`, `PricingRuleFormTest`, `SyncBasePricesCommandTest`;
- `PricingRuleCustomerMigrationTest`;
- additions to `SyncPullTest` and `TenantIsolation/ResourceMatrixTest`.

### Before merge / still open

- **The migration rehearsal on `rehearsal_testing` has not been run.** Artisan can't reach that database: `.env` sets
  `DB_TEST_PORT=3307`, but lerd's MySQL listens on 3306. The rehearsal also needs a fresh UAT snapshot.
- **The five items reopened in review on 24 November** are fixed (see PROGRESS), but their boxes stay unticked until
  they are reviewed.
- **The online `/api/v1` sale endpoint decision** (above).
- **Belongs to the app's paired release, not this PR:** the approver's till PIN, its lockout, and quoting from
  `unit_prices`. The server stays compatible with apps already in shops.

🤖 Generated with [Claude Code](https://claude.com/claude-code)
