# CLAUDE.md — POS (Point of Sale, Inventory & Retail Management)

> Authoritative, codebase-derived guide for Claude Code. Where this file and the aspirational
> standards in [.ai/general/](.ai/general/) disagree, this file describes **what the code actually
> does today**; `.ai/general` + the [laravel-standards](.claude/skills/laravel-standards/SKILL.md)
> skill describe the **target standard the team wants new code to move toward**. Read the
> "Two-standard reality" section before generating code — it is the single most important thing here.

## What this project is

A multi-shop retail Point-of-Sale and back-office system: products & variations, inventory/stock
movements with cost layers (COGS), sales & returns, customer credit accounts, suppliers & purchase
orders, expenses, cash registers, reporting, plus marketing (Meta/Google Ads, social posting) and
two-way e-commerce sync (WooCommerce & Shopify) and WhatsApp messaging (Meta Cloud API + unofficial
Baileys through Chatway Gateway). Server-rendered Blade admin UI + a Sanctum-protected JSON API
(consumed by a Flutter app — see [docs/flutter/](docs/flutter/)).

## Stack

- **PHP 8.2+** (Boost reports the runtime as 8.4), **Laravel 12** (streamlined Laravel 11+ structure).
- **Database: MySQL 8** (production will be MySQL). Locally it runs in the `lerd-mysql` container.
- ⚠️ **Live-data rule: development works as though the system is live and data is present.** Every
  database **except the test database** (a name ending in `_testing`) is treated as holding live data:
  - **No destructive commands** against it: no `migrate:fresh`/`--fresh`, `migrate:refresh`,
    `migrate:reset`, `migrate:rollback`, `db:wipe`, `TRUNCATE`, `DELETE FROM` without `WHERE`, or dropping
    tables with rows; and never `db:seed` without `--class=`.
  - **Take a snapshot before any migration or import**, and keep a way to restore it.
  - **Every schema change carries existing data across.** If you can't see how, stop and ask.
  - **The old (legacy) database is only ever read**, never written.
  - **The development database (`.env`) is UAT, which holds data.** lerd runs PHP in a container, so
    shell prefixes like `DB_DATABASE=… php artisan …` **never reach PHP**: artisan always uses the `.env`
    database unless given `--database=`. Run migrations, seeders and rehearsals only with
    `--database=<connection ending in _testing>` (`mysql_testing`, `rehearsal_testing`), and check the
    target before the first write.
  - A [PreToolUse hook](.claude/hooks/block-destructive-db.sh) blocks these commands mechanically: any
    artisan command that changes a database without `--database=…_testing`, and destructive SQL unless a
    `mysql` client command names only a `_testing` database. Its cases are in
    [tests/Fixtures/safety-hook-cases.php](tests/Fixtures/safety-hook-cases.php), run by
    [SafetyHookTest](tests/Feature/SafetyHookTest.php).
  A separate `audit` **SQLite** connection ([config/database.php](config/database.php),
  `database/audit.sqlite`) holds the audit trail. It has its **own migration repository**, so plain
  `migrate` does not create it — see the audit deploy command under Commands.
- **Auth/authz:** Laravel Sanctum (API tokens) + Spatie laravel-permission (roles/permissions) + policies.
- **Frontend:** Blade + a **static compiled Bootstrap 5 admin theme**. The real admin/POS/guest layouts
  ([resources/views/layouts/app.blade.php](resources/views/layouts/app.blade.php), `pos.blade.php`,
  `guest.blade.php`) load `public/assets/{css,js}/{vendor,app,icons}.min.*` via `{{ asset(...) }}` — **not**
  `@vite`. Views use the **Bootstrap 5 JS API** (`new bootstrap.Modal(...)`). Theme source lives in
  `public/assets/scss/`. See the [bootstrap-ui](.claude/skills/bootstrap-ui/SKILL.md) skill.
  ⚠️ The Vite/npm scaffolding (`resources/css/app.css` Tailwind directives, npm `bootstrap`, Alpine in
  `resources/js/app.js`) is **leftover Breeze boilerplate** used only by `welcome`, `auth`, and the demo
  layout — it is **not** how the production UI is styled. Do not build admin UI against Tailwind/Vite.
- **PDF:** barryvdh/laravel-dompdf (invoices, statements, reports → [resources/views/pdf/](resources/views/pdf/)).
- **Queues/cache/session:** database driver by default (`QUEUE_CONNECTION=database`).
- **Spam protection:** spatie/laravel-honeypot.
- **AI:** custom multi-driver `AiManager` ([app/Services/Ai/](app/Services/Ai/)) — drivers: `qwen`
  (default), `openai`, others; per-shop override via `Shop.settings.ai.provider`.
- **Tooling:** Pest 4 + PHPUnit 12, Laravel Pint, Boost (MCP), Pail, Sail, Breeze, Debugbar (dev).
- **WhatsApp (Baileys):** runs in **Chatway Gateway**, a separate service reached through the private
  `startappz/wa-gateway-laravel` package (Composer `vcs` repository; installing it needs a GitHub token with
  read access). [baileys-bridge/](baileys-bridge/) is the old in-repo Node bridge, kept only for
  `bin/export-to-gateway.js` (moves linked sessions across) until the cutover is done.

## Two-standard reality — READ BEFORE CODING

The shipped code and the written standards diverge. Do **not** blindly "fix" working code to match
the docs, and do **not** assume the docs describe reality. Concretely:

| Topic | What the code ACTUALLY does | What `.ai/general` / skills ASK for |
|---|---|---|
| Primary keys | `$table->id()` (auto-increment int) **plus** a separate `$table->uuid('uuid')->unique()` column | UUID primary keys (`HasUuids`) |
| Route binding | Web routes mostly bind explicitly (`{sale:uuid}`); API routes use implicit `{sale}`, which resolves by **uuid** for the 37 of 67 models that define `getRouteKeyName()`. A bare `{model}` on the other 30 binds by integer id — check the model before writing one | UUIDs in all URLs |
| API versioning | **Flat, unversioned** (`/api/products`, route names `api.products.index`) | `/api/v1/...` |
| API response shape | Minimal: `response()->json(['success' => true, 'data' => $paginator])` | Full envelope `{success, message, data, meta}` |
| Model casts | Mostly the `$casts` **property** (e.g. `Sale`); a few models use the `casts()` method (e.g. `Shop`). Match the file you're in | `casts()` method |
| Foreign keys | `foreignId(...)->constrained()` (integer FKs) | UUID FKs |
| Business logic | Service layer exists, but API controllers also hold inline `DB::transaction` logic | Thin controllers; logic in Actions/Services/Jobs |

**Rule of thumb:** match the conventions of the **sibling files you are editing**. When adding code to
existing modules, follow existing code (int PK + uuid column, flat API, `{success,data}`). The
`laravel-standards` skill is the team's stated direction for genuinely new subsystems — invoke it, but
if applying it would break consistency with the surrounding module, surface the conflict rather than
silently mixing patterns (see the skill's `CONFLICT:` protocol).

## Architecture patterns (as actually used)

- **Service layer** — services in [app/Services/](app/Services/), real ones including `ReportService`,
  `ReturnService`, `CreditAccountService`, `PricingService`, `StockAdjustmentService`, `ShopService`.
  Sub-namespaced for integrations: `Services/Integration/` (Shopify/WooCommerce), `Services/Ai/`,
  `Services/Social/`, `Services/Ads/`.
  ✅ `TaxService` (VAT engine), `VatReportService` (output-VAT summary) and `InvoiceNumberService`
  (gapless invoice sequences) are real — see [docs/vat.md](docs/vat.md).
  🔴 **Eight services are still EMPTY STUBS** — `SaleService`, `PaymentService`, `CustomerService`,
  `ExpenseService`, `ExpenseCategoryService`, `NotificationService`, `DashboardService`, `CostingService`.
  Sale/payment/expense logic lives **inline in the controllers**. Roughly 18 models are stubs too.
  Grep the real call path before trusting any class name; full list in
  [pos-domain-rules](.claude/skills/pos-domain-rules/SKILL.md).
  ✅ Previously-dead controllers are now implemented: `AlertController` (8 routes),
  `LowStockAlertController` (was 3 of 8 methods), `PaymentController` (reads `sale_payments`),
  `AuditLogController` + `AuditService`. `CostLayerController` and its 3 routes were **removed**;
  since SaaS stage 1b `cost_layers`/`cost_allocations` hold the FIFO layers, written by `StockLedger`.
- **Actions** — 88 single-purpose operations in [app/Actions/](app/Actions/) (flat, plus domain subfolders
  such as `Product/`, `Shop/`, `PurchaseOrder/`, `Campaign/`, `Social/`, `Baileys/`).
- **FormRequests** — almost every store/update has a FormRequest in [app/Http/Requests/](app/Http/Requests/);
  controllers call `$request->validated()`, never `$request->all()`.
- **Policies** — a policy exists for nearly every model ([app/Policies/](app/Policies/)); authorize resource actions.
- **Jobs** — async work in [app/Jobs/](app/Jobs/): e-commerce order/product sync, webhook processing,
  campaign post publishing.
- **Observers** — model lifecycle hooks in [app/Observers/](app/Observers/).
- **Notifications** — [app/Notifications/](app/Notifications/) with custom WhatsApp channel + message classes.
- **Enums** — status/type values in [app/Enums/](app/Enums/).
- **Audit** — ✅ implemented on the isolated `audit` connection. Capture is via the
  `App\Models\Concerns\Auditable` trait (one line per model) → `AuditableEvent` → `AuditLogger` listener,
  which **swallows failures** so a broken audit sink can never fail a sale. Rows are immutable (`save()`
  and `delete()` throw), secrets are stripped and PII masked, and reads go through `AuditService` gated on
  `audit.view`/`audit.export`. Schema is `database/migrations/audit/` — polymorphic `auditable_type`/
  `auditable_id`/`auditable_uuid` plus `event`, `status`, `user_*`, `shop_id`, `business_id`.
  Since SaaS stage 1c every row carries its **business**, and `AuditService` and the `AuditLog` route
  binding read only the current business (another business's row is a 404, even for an owner). Rows
  written before have no business until `php artisan audit:backfill-business --apply`.
  **Audited models:** Sale, Product, User, CashRegister, Expense, StockAdjustment, Shop, Role,
  CreditAccount, CreditTransaction, SaleReturn, Refund, SyncIssue, and since stage 10 CashPayout, RefundDue
  and SaleVoidRequest (add `use Auditable;` for more).
  **Authorization grants** (role/permission attach+detach) are audited via Spatie events —
  `config('permission.events_enabled')` is now `true` and `AuditAuthorizationChanges` listens; those are
  pivot writes, so no model event fires.
  See the [laravel-audit](.claude/skills/laravel-audit/SKILL.md) skill.
- **Models are flat** in [app/Models/](app/Models/); soft deletes + `created_by`/`updated_by` tracking are common.
- **Multi-tenancy (SaaS stage 1a)** — the app is multi-tenant: **Business → Shop**, one login with
  memberships in several businesses (`business_user`, `users.default_business_id`). See
  [docs/saas/](docs/saas/) for the plan and stages.
  - **The current business** is `App\Support\Tenancy\TenantContext`, set by `ResolveTenant` after
    authentication (web: the session's business, re-checked against membership; API tokens: the user's
    default business). Code with no signed-in user (jobs, commands, webhooks) must set it:
    `app(TenantContext::class)->run($business, function () { … })`.
  - **Background work acts for one business (stage 1c).** Queued jobs, listeners, notifications and mail
    carry the business they were dispatched for (hidden log context, restored by the worker); don't
    *return* a pending dispatch out of `run()` (`fn () => Job::dispatch()`), it would be queued after the
    business is restored. Scheduler sweeps use `TenantContext::eachBusiness()` (active businesses only).
    A console command on tenant data uses the `RunsForBusiness` trait (`--business=<id|uuid>`, implement
    `handleForBusiness()`). Code with no signed-in user and no business is **refused**
    (`MissingTenantContext`), in production too.
  - **Every tenant model carries a global scope**: `BelongsToBusiness` (`BusinessScope`) for business-owned
    models (shops, products, variations, the 7 lists, customers, credit accounts…), `BelongsToShop`
    (`ShopAccessScope`) for shop-owned ones. A **new model with `business_id` or `shop_id` must use one**
    (`TenantScopeReflectionTest` fails otherwise). With no business set: local/testing throw
    `MissingTenantContext`; production gives a signed-in user no rows and refuses code with no user.
  - **Shop access is default-deny**: the owner sees every shop of the business; other members only their
    assigned shops; none assigned means none. The owner is `super-admin` **in the current business** until
    Phase 3 (`User::isBusinessOwner()`, `Gate::before`). Roles are per business (Spatie teams on
    `business_id`); seeded roles are shared templates (`business_id` NULL).
  - **Validation**: `exists:` rules are viewer-aware automatically (`TenantPresenceVerifier`). For
    uniqueness use `new UniqueForTenant(Model::class, 'code')`, **not** `unique:` (keys are per business and
    ignore soft-deleted rows).
  - **The isolation suite** (Phase 2: `tests/Feature/TenantIsolation` plus `tests/Feature/Tenancy`, run by the
    local pre-push checks on SQLite and MySQL; see "Before pushing" below) must stay green. **Every new model, route or endpoint adds its row
    to `TenantIsolation/ResourceMatrixTest`** (and, for a page, appears in the canary crawl automatically; a
    new kind of record gets a marker in `tests/Support/Canaries.php`). Users carry no tenant scope: `User`
    binds only members of the current business.
  - **Never lift the scopes** with `withoutGlobalScopes()` or `TenantContext::bypass()` without adding the
    place, and why, to `tests/Unit/TenantScopeBypassTest.php`. Query-builder queries (`DB::table()`)
    reach no scope: restrict them with `app(TenantContext::class)->restrictToShops($query, 'table.shop_id')`
    (or `restrictToBusiness()`), and list the file with its reason in `tests/Unit/RawQueryScopeTest.php`.
    An allowed-shops list is always explicit: empty means **no** shops, never all.
  - **Users carry no tenant scope** (one login, several businesses): every user listing applies
    `User::inCurrentBusiness()`.
  - **Cache keys** go through `TenantContext::cacheKey('name')` (`CacheKeyScopeTest`).
  - **Files** go through `App\Support\Tenancy\TenantFiles`: everything under `{business uuid}/`, within a
    per-business quota (`TENANT_FILES_QUOTA_BYTES`, 2 GB). Private files (WhatsApp media, profile photos)
    are on the `tenant` disk, served only by the signed-in `tenant-files.show` route; **product images stay
    public** under the prefix because the Flutter app and the online stores load them unsigned. Files from
    before stage 1c move with `php artisan files:move-to-business --business=<id> --apply`.
  - **Products** always have a hidden default variation; per-shop stock rows live in `shop_variation`
    (`(shop_id, variation_id)`), the **only** stock source (stage 1b). `stock_quantity` on Product and
    ProductVariation is a computed attribute (`HasShopStock`): the request's shop, else the viewer's
    accessible shops; `withStockOnHand()` loads it in one query. Every stock change goes through
    `App\Services\Stock\StockLedger` (see Money/stock below). A customer has **one** credit account, business-wide.
  - **Tests** run inside a "Test Business" (`tests/Pest.php`); use `tests/Support/TwoBusinesses.php` for
    isolation, `assignToNewShops($user)` for staff of the scenario's shops, `sharedRole('name')` for roles.
  - The legacy `auth()->user()->shop_id ?? Shop::first()?->id` fallbacks still exist; they are now limited to
    the user's accessible shops.

## Coding standards to follow

- PHP: curly braces always; constructor property promotion; explicit param + return types; PHPDoc over
  inline comments; TitleCase enum cases.
- Eloquent over raw SQL; eager-load (`with`, `withCount`) to avoid N+1; `$fillable` on every model.
- Blade: escape with `{{ }}`, avoid `{!! !!}` on user content; `@csrf` + `@honeypot` on web forms; wrap
  user-facing strings in `__()`.
- Bootstrap 5 markup + the **BS5 JS API** (`new bootstrap.Modal(...)`), never BS4 jQuery plugin calls
  (`$('#x').modal()`) — see the [bootstrap-ui](.claude/skills/bootstrap-ui/SKILL.md) skill.
- Config via `config()`, never `env()` outside `config/`.
- Run `vendor/bin/pint` before finishing PHP changes.

## Key integrations

- **WooCommerce & Shopify** (two-way): product + order sync services in `Services/Integration/`; inbound
  webhooks at `POST /api/webhooks/woocommerce/{shop:uuid}` and `/shopify/{shop:uuid}` (HMAC-verified),
  handled by `WebhookController` → queued `ProcessOrderWebhookJob` / sync jobs. `ProductEcommerceSync`
  model maps local products to platform product IDs.
- **WhatsApp** — two paths: (1) Meta Cloud API (`config('services.whatsapp')`, `WhatsAppService`);
  (2) **Baileys** via Chatway Gateway — outbound through the package's `WaGateway` client
  (`WA_GATEWAY_URL` / `WA_GATEWAY_TOKEN`, [config/wa-gateway.php](config/wa-gateway.php)); inbound at
  `POST /wa-gateway/webhook`, which the package verifies (`WA_GATEWAY_WEBHOOK_SECRET`) and turns into
  events handled by [HandleGatewayWebhooks](app/Listeners/Baileys/HandleGatewayWebhooks.php). Controllers
  under `Controllers/Baileys/`, jobs on the `baileys` queue. Gateway delivery is at least once and
  **unordered**: dedupe on `wa_message_id`, and let session events and receipts only move forward.
  ⚠️ The Cloud API path can only send **free-form text inside a 24-hour customer-initiated window**
  (Meta error `131047` otherwise), so for a walk-in customer it effectively always fails and falls back
  to SMS. Anything that must reach a cold contact goes over **Baileys**, which has no such window.
- **Sale invoice delivery** — a completed sale sends the customer their invoice **PDF** over WhatsApp.
  `SendSaleNotifications` (called by BOTH `SaleController`s — web and API) fans out to the Cloud API
  text receipt and queues `SendSaleInvoiceViaBaileysJob` → `NotifyCustomerOfSale`, which renders
  `GenerateSaleInvoicePdf` and sends it as a `document` with the receipt as caption. The PDF bytes go
  to the gateway **inline**, so it never has to reach back into Laravel; the signed
  `sales.invoice-pdf` URL is still recorded on the message for re-download. Falls back to plain
  text if dompdf fails. `paymentReceived()` re-sends a PAID invoice when a balance is cleared.
- **Per-shop sale-message switches** — three per shop, stored in `Shop.settings['sale_notifications']`
  and toggled from the Baileys sessions screen (`baileys.automation.saleNotifications`):
  `all` (master), `invoice_pdf` (Baileys document), `text_receipt` (Cloud API text — also gates
  `CreditBalanceNotification` and `PaymentReceivedNotification`). Read them via
  `Shop::notifiesOnSale()` / `notifiesInvoiceOnSale()` / `notifiesReceiptOnSale()` — those return the
  **effective** value (master AND channel); `saleNotificationEnabled($channel)` returns the raw
  per-channel position, which is what the UI renders so the master switch is non-destructive.
  Defaults preserve pre-switch behaviour: everything on, with `invoice_pdf` still honouring
  `BAILEYS_NOTIFY_ON_SALE`. **Any new sale-triggered customer message must check the relevant switch.**
- **Meta Ads + Google Ads** (`Services/Ads/`) and **Social posting** (`Services/Social/`, driver-based);
  OAuth app creds in `config/services.php`, per-shop tokens stored **encrypted** on `social_accounts`.
- **AI** — call through `AiManager` / the AI manager binding, not a hardcoded provider.
- **Mail** — Postmark/Resend/SES configured; default mailer `log` in dev.

## Security rules

- Authenticate every protected route (`auth`, `auth:sanctum`); authorize via policy/permission
  (`{resource}.{action}` naming) on every resource action.
- Validate with FormRequests + `$request->validated()`; never `$request->all()`.
- `@csrf` + `@honeypot` on web forms; webhooks verified by HMAC signature (not session auth).
- Public document links (invoices, statements) use **expiring signed URLs** from
  `App\Support\DocumentLinks::signed()` (`DOCUMENT_LINK_DAYS`, 30), behind `->middleware('signed')`.
- Encrypt PII / tokens at rest (`Crypt`) — already done for social account tokens; follow that pattern.
- Secrets only in `.env`/config; never log tokens/passwords/PII; `APP_DEBUG=false` in production.

## What NOT to do

- Don't build admin UI against **Tailwind** or `@vite` — the production layouts use the **static compiled
  Bootstrap theme** in `public/assets/` via `asset()`. The `resources/css/app.css` Tailwind directives and
  npm `bootstrap`/Vite are unused Breeze leftovers. Use Bootstrap 5 markup + the BS5 JS API.
- Don't convert existing integer-PK tables to UUID PKs, or version the existing flat API, or rewrite
  existing `{success,data}` responses into a different envelope — that breaks the Flutter client and
  existing modules. Match siblings.
- Don't `$request->all()`, don't write raw interpolated SQL, don't `env()` outside config.
- Don't run destructive DB commands — see Commands below. Never `migrate:fresh`/`migrate --fresh`.
- Don't bypass shop scoping on shop-owned queries.

## Testing conventions

- **Pest 4** ([tests/Feature](tests/), [tests/Unit](tests/)); most tests are feature tests.
- Create: `php artisan make:test --pest {name}` (`--unit` for unit). Run: `php artisan test --compact`
  or `--filter=Name`.
- Tests must **not** wipe/truncate the real DB. Use an isolated test DB / transactions; never
  `RefreshDatabase` against shared data. See [.ai/general/safe-testing-guide.md](.ai/general/safe-testing-guide.md).
- Do not delete tests without approval.
- **Browser/UI runs follow the same rule as tests:** only against a `_testing` database (restored from a
  snapshot), never the `.env` (UAT) database. The destructive-DB hook cannot see what a browser does, so
  clicking "Complete sale" against UAT would write real rows.

## Commands Claude should know

```bash
composer run dev          # serve + queue:listen + pail logs + vite, all at once
php artisan serve         # app server only
npm run dev / npm run build  # Vite — only affects Breeze leftover pages (welcome/auth/demo); the
                             # admin/POS UI is the static public/assets/ theme and needs no build step
# ⚠️ Named queues: a bare `queue:work`/`queue:listen` drains ONLY `default`, so every WhatsApp
# notification, invoice and sync job silently piles up in the `jobs` table. ALWAYS name them:
php artisan queue:work --queue=default,whatsapp-notifications,order-notifications,baileys,ecommerce --tries=3
# Diagnose a "notifications never arrive" report with:  select queue, count(*) from jobs group by queue;
php artisan db:snapshot   # read-only snapshot of the .env database → storage/app/snapshots/ (take one before any migration)
php artisan db:restore-snapshot FILE --database=rehearsal_testing --yes   # only into a _testing database
php artisan migrate --database=rehearsal_testing   # rehearse migrations on the scratch database first
php artisan migrate       # apply migrations to the .env database (UAT): the user runs this, after a snapshot
# ⚠️ Deploy: `php artisan migrate`, then `php artisan permissions:sync`, never the reverse. The role
# rollout backfill runs inside the migrations and must record removals (role_revoked_permissions)
# before any sync, or a sync would give a business back a permission its owner took away (stage 10).
php artisan permissions:sync   # PermissionSeeder then RoleSeeder; template grants reach every copy, minus recorded removals
# Background work every environment needs (stage 10): `schedule:run` every minute (it runs the hourly
# `approvals:remind`, which reminds approvers and expires void requests after 48h) and a queue worker
# that includes `default` (approval and refund-owed notifications are queued there).
# ⚠️ Since SaaS stage 1a the migrations are a clean baseline: their first migration REFUSES a database
# that already has tables (DB_BASELINE_FORCE overrides). Pre-SaaS data crosses by the one-off import
# into a freshly migrated database — the legacy database is only read (rehearse into import_testing):
php artisan saas:import-legacy --from=dataset_testing --database=import_testing --business-name="Name"
# After stage 1a merges, schema changes are additive migrations again, each carrying data across.
# ⚠️ The audit trail lives on a SEPARATE connection with its OWN migration
# repository, so plain `migrate` does NOT create it. Every environment must run:
php artisan migrate --database=audit --path=database/migrations/audit
# (the SQLite file is gitignored — `touch database/audit.sqlite` first if missing)
php artisan audit:backfill-business            # dry run; --apply fills business_id on older audit rows
# Stock snapshots (stage 11c): scheduled every 15 minutes and daily. A business's ledger start is recorded once, first:
php artisan stock:ledger-start --business=1         # dry run; --apply records the first batch's time (days before are 'late')
php artisan stock:snapshot                          # the nightly run, also by hand (takes every day since a shop's last run)
# Prices (stage 11b): base units carry their product's price; fix products repriced before 11b (dry run, then --apply):
php artisan catalogue:sync-base-prices --business=1
# Commands on tenant data act for one business (stage 1c): --business=<id or uuid>, required when
# there are several. Files from before stage 1c move into the business's folder:
php artisan files:move-to-business --business=1   # dry run; --apply, then --apply --delete-originals
php artisan pail          # tail logs
vendor/bin/pint           # format PHP (run before finishing)
php artisan test --compact            # run tests
php artisan route:list --path=api     # inspect API routes
# WhatsApp (Baileys) runs in Chatway Gateway, not in this repo; Composer needs a GitHub token to
# install its client package: COMPOSER_AUTH='{"github-oauth":{"github.com":"<token>"}}' composer install
# Project-specific commands:
php artisan ecommerce:sync-products --business=1   # SyncEcommerceProducts
# (BackfillShopProductPivot exists in app/Console/Commands)
# Mobile client contract — run after ANY change to routes/api.php:
php artisan mobile:contract-diff              # needs MOBILE_APP_PATH in .env
php artisan mobile:contract-diff --fail-on-drift   # non-zero exit for CI
```

### Before pushing (there is no CI)

Run these locally and push only when all pass; they are what the removed GitHub Actions workflow ran:

```bash
vendor/bin/pint --test --diff=origin/main                              # style, on the files the branch changes
php artisan test --compact                                             # full suite on SQLite (isolation suite included)
vendor/bin/pest --configuration=phpunit.mysql.local.xml --compact      # full suite on MySQL 8, both API contract tests included
```

`SafetyHookTest` skips inside lerd's PHP container (no `jq`); when the hook or its cases change, run the cases
through `.claude/hooks/block-destructive-db.sh` on the host.

### Pull requests

There is no CI, so the PR description is the only record of what was verified. Every PR needs:

1. **`/pr-checklist` passed.** Its Step 4 runs the "Before pushing" block above; that block is the single
   source of truth for the gate, so don't copy its commands elsewhere. Filtered test runs are fine while
   iterating but are not enough to open a PR.
2. **A body with** Why, What changed, UI flow (GIF + screenshots, for any user-visible change), How I
   tested, and Deploy notes. The [pr-with-ui-evidence](.claude/skills/pr-with-ui-evidence/SKILL.md) skill
   produces it: it exercises the flow in a browser, fixes failures, and records the run.
3. **UI runs only against a `_testing` database** restored from a snapshot, never UAT (see Testing
   conventions).

Commit and push only when asked; asking for a PR counts as that ask. Never push to `main`.

Prefer Laravel Boost MCP tools (`search-docs`, `database-query`, `database-schema`, `list-artisan-commands`,
`get-absolute-url`, `browser-logs`) over manual equivalents. The app is served by Laravel Herd at a
`*.test` host — use `get-absolute-url` for URLs.

## Files Claude should read before editing

1. [app/Http/Controllers/Api/SaleController.php](app/Http/Controllers/Api/SaleController.php) — canonical
   API controller (response shape, shop scoping, inline `DB` transaction style).
2. [app/Models/Sale.php](app/Models/Sale.php) — model conventions (int PK + `uuid`, `getRouteKeyName`,
   `$casts` property, `$fillable`, typed relationships).
3. [routes/api.php](routes/api.php) & [routes/web.php](routes/web.php) — flat API naming + web binding by uuid.
4. [.claude/skills/laravel-standards/SKILL.md](.claude/skills/laravel-standards/SKILL.md) — index of the
   focused skills + hard safety rules.
5. The matching **sibling** service/request/policy for whatever domain you're touching.

## Skills & agents (load the focused one for your task)

[.claude/skills/](.claude/skills/) holds 18 skills derived from `.ai/general` plus the codebase itself:
`laravel-standards` (index), `-security`, `-database`, `-api`, `-routing`, `-authorization`, `-audit`,
`-architecture`, `-performance`, `-testing`, `-documentation`, `-integrations`, `bootstrap-ui`,
`ui-design-standards`, `pr-checklist`, `pr-with-ui-evidence`, `pos-domain-rules`, `flutter-api-contract`. Prefer the specific
skill over reasoning from generic Laravel habit — each one records where this codebase diverges from the
written standards.

[.claude/agents/](.claude/agents/) holds 11 specialist subagents (`pos-security-auditor`,
`pos-standards-reviewer`, `pos-performance-analyst` — read-only; plus `pos-api-developer`,
`pos-database-architect`, `pos-integration-engineer`, `pos-test-engineer`, `pos-ui-builder`,
`pos-audit-engineer`, `pos-docs-writer`, `pos-mobile-bridge`).

## The Flutter client is a live contract

The JSON API is consumed by a **separately deployed Flutter app** at
`~/Documents/Development/Flutter/pos` (set `MOBILE_APP_PATH` in `.env`). It parses every field
defensively, so a renamed field or a new enum case fails **silently** — a `0.00` total on a till receipt,
not an exception. Load [flutter-api-contract](.claude/skills/flutter-api-contract/SKILL.md) before
touching `/api`, and run `php artisan mobile:contract-diff` after. The app has its own mirrored skill
(`pos-backend-contract`) and agent (`pos-flutter-feature-builder`) in `.claude/` on that side.

⚠️ [.github/](.github/) contains a **separate, older** Copilot guidance set (`agents/`, `instructions/`,
`skills/`, `prompts/`) that contradicts the above in places — it still teaches `/api/v1` versioning and
per-policy super-admin bypasses. Treat `.claude/` as authoritative for Claude Code.

## Things to always check before generating code

- **Match the sibling module's pattern**, not the aspirational docs (see "Two-standard reality").
- **Shop scope**: shop-owned queries must filter by the current user's shop.
- **New model** → does it need a `uuid` column + `getRouteKeyName()`, soft deletes, `created_by`/`updated_by`,
  a FormRequest, a Policy, and a factory? Check siblings.
- **VAT / tax**: never trust a client-supplied `tax_amount`. VAT is computed server-side by
  `TaxService` via the shared `CalculateSaleTotals` action, gated per shop on `shops.vat_registered`
  (default **false**, which preserves the legacy passthrough). Products carry a nullable `tax_class`
  (`App\Enums\TaxClass` — Kenyan 16% standard / 8% reduced / zero-rated / exempt / non-VAT, with KRA
  category codes). `sales.tax_inclusive` records which formula produced `total_amount`, because
  inclusive and exclusive pricing do not add up the same way. **Profit is net of VAT**:
  `total_profit = total_amount - tax_amount - total_cost`. Read
  [docs/vat.md](docs/vat.md) before touching tax, sale totals or invoice numbering.
- **Prices (stage 11b)** come from `App\Support\Pricing\PriceResolver::quote()`, never from `selling_price` directly:
  the unit's price (the shop's `shop_unit_prices` row, else the unit's own, else base x factor; wholesale for a
  wholesale customer), then the best quantity-break rule (its price **per base unit** x factor; thresholds in whole
  base units summed across the sale's lines of the variation, or of the rule's unit), the **lower** of the two — a rule
  never raises a price. The server checks every recorded sale against it (`CheckSalePrices`), one cent per line of
  tolerance: online a lower price needs `sales.override-price` and is otherwise refused; a till's push is recorded and
  reviewed as `price_mismatch`. Discounts above the person's role limit (`roles.max_discount_percent`, NULL = none)
  need a `sales.override-price` approver. A base unit carries its variation's prices (model hooks keep them in step).
  Details in [pos-domain-rules](.claude/skills/pos-domain-rules/SKILL.md#pricing-resolution-stage-11b) and
  [stage 11b](docs/saas/stages/11b-prices-and-discounts.md).
- **Invoice numbers** come from `InvoiceNumberService`, never `Str::random()`: a till numbers in its
  register's series (`INV-{shop}-{register}-{year}-{n}`); everything the server numbers (web POS, flat
  API, online orders, abandoned carts) takes the shop's **web series** `nextWeb()`
  (`INV-{shop}-W-{year}-{n}`, stage 10). Register codes are `R` + digits (`W` reserved). The year is the
  shop's local date. Nothing may parse an invoice number: treat it as an opaque string.
- **Money/stock**: amounts are `decimal(10,2)`; stock quantities are `decimal(15,3)` and unit costs per base unit `decimal(15,4)` (stage 11): read and compare them with `bcmath`, never float. Stock is held and sold in base units; a sale line names a unit (`unit_id`) and its `base_quantity`. Expiry and FEFO are in `App\Support\Stock\Expiry`; `cost_layers` carry the batch number and expiry.
  **Since SaaS stage 1b every stock change goes through `StockLedger`** (`receive`, `consume`,
  `sellItem`, `setLevel`): it locks the `shop_variation` row, changes it by a delta, writes a
  `StockMovement`, and creates or consumes FIFO cost layers per shop and variation. All four sale paths
  call `sellItem()` then `recostSale()`; restockable customer returns go back in at the sold cost.
  **Never write stock any other way.** COGS is the FIFO cost of the layers a line consumed; a sale below
  zero is costed provisionally (`fallbackCost()`) and re-costed when stock arrives. `CostingService`,
  the `CostingMethod` enum and `sale_item_stock_allocations` remain unused.
  **Read [pos-domain-rules](.claude/skills/pos-domain-rules/SKILL.md) before touching stock, cost,
  returns, credit, registers, or per-shop attribution.**
- **Stage 10 rules** (details in [docs/saas/stages/10-stock-correctness-and-voids.md](docs/saas/stages/10-stock-correctness-and-voids.md)):
  - **Every line takes stock from the selling shop** (the sale's shop), never the product's `shop_id`.
  - **Voids release stock** (`StockLedger::release()`, `SALE_VOID`) and hand the money back (`VoidSale`,
    `VoidRefunds`): cash from the voider's own open session (a till's void: that till's session), else a
    refund owed (`refunds_due`); card, M-Pesa, bank and cheque are always owed; store money never.
  - **Only `sales.void` voids**, within the business's void window (default: while the sale's register
    session is open, never past the shop's midnight); past it 422 `void_window_closed`. Someone without it
    requests a void (`sale_void_requests`).
  - **Completed sales can't be deleted** (void them); only draft or pending sales with no payments are
    deleted, and `Sale` soft-deletes: raw `sales` queries must add `whereNull('sales.deleted_at')`.
  - **`sale_items.cost_known`** is false when any unit came from a batch with no cost.
  - **Clerks hold no cost permission**; the flat API sends `cost_price: null` without `products.view-cost`.
  - **Approvals** (adjustments, void requests, refunds owed) go through `App\Support\Approvals`: by
    permission and shop access, never the requester (a sole owner excepted, with a note), notified,
    first approver wins. Any new sale-triggered approval uses it.
  - **New permissions** go in `PermissionSeeder` and the role grants, with a rollout test; removals from
    roles are recorded in `role_revoked_permissions` (`RevokeTemplatePermissions`); `permissions:sync`
    runs on deploy after the migrations.
- **AI calls** go through `AiManager` (respect per-shop provider); **e-commerce/WhatsApp** go through their
  services + queued jobs, never inline HTTP in a controller. ⚠️ Only the `qwen` and `null` AI drivers are
  actually implemented — `openai`/`claude`/`gemini` are configured and offered in the UI but fall back to
  `NullDriver`, producing silently empty output.
- Run `vendor/bin/pint` and the relevant tests before declaring done. (A PostToolUse hook already runs Pint
  on each edited PHP file.)

## ⚠ Gaps Found

Reported from evidence in the repo — not invented:

- **`.env.example` is still missing some keys that the code reads.** `config/services.php` references env
  vars absent from `.env.example`: `POSTMARK_API_KEY`, `RESEND_API_KEY`,
  `SLACK_BOT_USER_OAUTH_TOKEN`/`SLACK_BOT_USER_DEFAULT_CHANNEL`, `WHATSAPP_API_URL`/`WHATSAPP_API_TOKEN`/
  `WHATSAPP_PHONE_NUMBER_ID`, `META_APP_ID`/`META_APP_SECRET`/`META_GRAPH_VERSION`/`META_REDIRECT_URI`,
  and `GOOGLE_ADS_*`. Add these to `.env.example`.
  ✅ The `config/ai.php` keys (`AI_DRIVER`, `QWEN_*`, `OPENAI_*`, `ANTHROPIC_*`, `GEMINI_*`) and
  `AUDIT_DB_DATABASE` **are now present**; Baileys keys always were.
- ✅ **FIXED — all four AI providers now have drivers.** `AiProvider` offers qwen/openai/claude/gemini in
  the campaign form, but `AiManager::build()` only constructed `qwen`, and `forShop()` caught the resulting
  `InvalidArgumentException` into `NullDriver` — so picking claude/openai/gemini silently produced
  deterministic template text that read like bland model output. `ClaudeDriver` (Anthropic Messages API,
  `output_config.format` JSON schema, explicit `stop_reason: refusal` handling), `OpenAiDriver`
  (chat-completions) and `GeminiDriver` (`generateContent`) are implemented and registered; the fallback
  now logs. Covered by [AiDriverTest](tests/Feature/AiDriverTest.php).
  ⚠️ `config/ai.php` pins `claude-opus-5`; the Gemini default (`gemini-2.0-flash`) is **unverified** —
  check Google's current model list, since a retired id degrades to the template stub.
- ✅ **FIXED — the WooCommerce webhook used to fail open.** It wrapped HMAC verification in
  `if ($webhookSecret)`, so a shop with no configured secret accepted any unauthenticated POST and created
  orders from it. All three webhook handlers now fail closed, locked in by
  [tests/Feature/WebhookSignatureVerificationTest.php](tests/Feature/WebhookSignatureVerificationTest.php).
  ⚠️ **Operational precondition:** each shop with a WooCommerce integration must now have an encrypted
  `webhook_secret` in `settings.integrations.woocommerce`, or its webhooks are rejected with 400.
- ✅ **FIXED — API rate limiting.** `bootstrap/app.php` now appends `throttle:api` to the api middleware
  group (so new endpoints are covered by default), with named `auth`/`writes`/`destructive`/`webhooks`
  limiters registered in `AppServiceProvider` and limits in [config/ratelimit.php](config/ratelimit.php).
  All 109 api routes are covered; pinned by tests/Feature/ApiRateLimitTest.php.
- ✅ **FIXED — the dead controller routes.** `alerts.*`, `low-stock-alerts.*`, `payments.*` and
  `audit-logs.*` are implemented; `cost-layers.*` was removed as unused scaffolding.
- ✅ **FIXED — the "order-dependent" test failure was never order-dependent.**
  `SaleNotificationsTest > it sends CreditBalanceNotification for credit sales` was a **50/50 coin flip**:
  `CustomerFactory` sets `'customer_type' => fake()->randomElement(['retail', 'wholesale'])`, and
  `StoreSaleRequest` rejects credit sales for retail customers ("Credit sales are only available for
  wholesale customers"), so the POST failed validation and dispatched no notification. Running other
  files first merely reshuffled the faker sequence. The test now forces `customer_type => 'wholesale'`.
  ⚠️ **Same trap elsewhere:** any test that exercises credit must force `customer_type`, or use the
  `CustomerFactory::withCredit()` / `wholesale()` states — never the bare factory.
- ⚠️ **The suite needs `memory_limit=512M`** (now set in `phpunit.xml`). At the old 128M it died mid-run,
  which is why a complete result was never seen.
- ✅ **FIXED — the e-commerce importers wrote a SELLING price into `cost_price`, producing negative profit.**
  `WooCommerceProductSyncService` mapped `cost_price = regular_price` (the pre-discount selling price;
  Woo core has **no** cost-of-goods field) and `ShopifyProductSyncService` mapped
  `cost_price = compare_at_price ?? price` (the struck-through "was" price). Both sit at or above what the
  customer pays, so **60 of 78 live products had `cost_price > selling_price`** and **19 of 25 sales
  reported negative profit** (−17,055 net). Both services now leave the cost **NULL** unless a real one is
  available — a Woo cost-of-goods meta key (`_wc_cog_cost` et al.) or Shopify's `inventory_item.cost` — and
  **never overwrite a cost that already exists locally** on re-sync. `BackfillShopProductPivot` no longer
  derives cost from platform prices, and `syncToPlatform` no longer publishes the purchase cost to Shopify
  as `compare_at_price`. Covered by [PurchaseCostTest](tests/Feature/PurchaseCostTest.php).
  - `products.cost_price` / `product_variations.cost_price` are now **nullable**: NULL means "cost unknown",
    which is distinct from a genuine zero. `Product::boot` no longer coerces blank to 0, and the
    `CreateProductAction`/`UpdateProductAction` defaults are NULL. Use `Product::hasPurchaseCost()` and the
    `missingPurchaseCost()` / `costAboveSellingPrice()` scopes rather than testing the column directly.
  - ⚠️ **`sale_items.unit_cost` is NOT NULL**, so every sale path coalesces the cost: both `SaleController`s
    use `(… ->cost_price) ?? 0`. **Any new code reading `cost_price` for arithmetic must do the same** or a
    sale of an uncosted product throws.
  - **Rollout order matters**: `php artisan migrate` → `php artisan db:seed --class=PermissionSeeder` +
    `--class=RoleSeeder` (adds/grants `products.set-cost`) → `php artisan products:repair-purchase-cost`
    (dry run) → `--apply` → enter real costs at **Products → Purchase Costs**
    (`products.purchase-costs.index`, gated by `ProductPolicy::setCost`) →
    `php artisan sales:recompute-profit` (dry run) → `--apply`. `sales:recompute-profit` **skips** any sale
    still containing an uncosted product rather than zeroing it, so it is safe to run early and repeatedly;
    `--zero-unknown` overrides that. **Full command reference: [docs/purchase-costs.md](docs/purchase-costs.md).**
  - ⚠️ Between clearing the bad costs and entering the real ones, sales record **zero COGS**, so profit is
    *overstated* rather than negative. `sales:recompute-profit` corrects those retroactively.
- ✅ **FIXED — VAT was never calculated and profit counted it as margin.** `tax_amount` was a
  client-supplied number the server stored verbatim (`StoreSaleRequest`: `numeric|min:0|max:100000`),
  and `total_profit` was `total_amount - total_cost` where `total_amount` already contained the tax —
  so the VAT owed to KRA, plus the recharged delivery/packaging/other fees, were all booked as
  profit. There is now a server-side VAT engine (`TaxService` + `CalculateSaleTotals`, shared by both
  `SaleController`s), per-product tax classes, per-line tax snapshots, a VAT summary report at
  `reports.vat`, and `total_profit = total_amount - tax_amount - total_cost`.
  `sales:recompute-profit` carried the same bug and was fixed with it, so it doubles as the
  retroactive repair. Covered by [SaleVatTest](tests/Feature/SaleVatTest.php),
  [TaxServiceTest](tests/Feature/TaxServiceTest.php) and [VatReportTest](tests/Feature/VatReportTest.php).
  ⚠️ The engine stays **off** until a shop is flagged `vat_registered`, and switching a shop to
  **exclusive** pricing needs a paired Flutter change — the app computes the displayed total locally.
- ✅ **FIXED — invoice numbers were random.** `'INV-'.Str::random(8)` on a `unique` column: not a
  serial number, and a collision would fail a sale at the till. Now a gapless sequence
  (`invoice_sequences` + `InvoiceNumberService`), per register since stage 1b:
  `INV-NRB-R1-2026-000123`. Tested concurrently on MySQL (`InvoiceNumberConcurrencyTest`).
- ✅ **FIXED — `UpdateShopAction` replaced `settings` wholesale**, so saving one settings panel would
  drop every other section (sale-notification switches, integrations). It now merges into the stored
  blob before `processIntegrations` prunes disabled integrations.
- **Customer phone numbers now have a canonical form.** `customers.phone` keeps whatever the cashier
  typed; `customers.phone_normalized` holds the MSISDN (`254712345678`), maintained on write and
  queryable via `Customer::wherePhone()`. Backfill historic rows with
  `php artisan customers:normalize-phones --apply`. Use `App\Support\PhoneNumber` for any new
  number handling.
- ✅ **FIXED (SaaS stage 1b) — stock had no single ledger.** Sales wrote no `StockMovement`, customer
  returns never restocked, and `RecordStockMovement` had a lost-update race. All stock now moves
  through `StockLedger` (row lock + delta), with a movement per change; sales before stage 1b still
  have no movement rows.
- **Security baseline items still pending** (per `.ai/general/SECURITY_ENFORCEMENT.md`): no security-headers
  middleware, `Password::defaults()` not applied, HTTPS not forced in production, honeypot missing from most
  forms.
- **Performance basics unused**: no `Cache::` usage in `app/` beyond one SMS service, and no
  `chunk()`/`chunkById()`/`lazy()`/`cursor()` anywhere — exports and reports materialise everything.
  Several report queries use `whereDate()` on indexed columns, defeating the `['shop_id','created_at']`
  indexes. 5 `Http::` calls in `Services/Integration/` have no timeout; only 2 of 6 jobs implement `failed()`.
- 🔴 **The queue worker must name its queues, and nothing in the repo proves production does.** All
  customer messaging is queued on **named** queues (`whatsapp-notifications`, `baileys`,
  `order-notifications`, `ecommerce`); a default worker drains none of them. `composer run dev` now
  passes the full `--queue=` list, but production deployment is undocumented — if WhatsApp "stopped
  working", check the worker's queue list *first*, then `select queue, count(*) from jobs group by queue;`
- **No CI, CD or container config.** The GitHub Actions workflow was removed (24 October 2026: runs took too
  long); tests are run locally before pushing (see "Before pushing" under Commands). There's no
`Dockerfile` or `docker-compose.yml`. Deployment is undocumented, and nothing establishes that the **queue worker** and
  **`schedule:run`** are running in production — without them, every sync job and the campaign sweep silently
  never execute.
- **Dead frontend scaffolding.** `resources/css/app.css` holds Tailwind directives and `package.json`
  carries an npm `bootstrap` dep, but the production UI is the static `public/assets/` theme. Consider
  removing the unused Breeze/Tailwind scaffolding to avoid confusion, or wiring it intentionally.
- **`.ai/general` has stale content.** `safe-testing-guide.md` claims the sqlite lines in `phpunit.xml` are
  commented out (they are not — the suite correctly targets `:memory:`) and references another project's
  database and scripts. `0.2 ui_design_guide.md` points at a `designs/theme/` directory that doesn't exist.
  `README.md` still lists Tailwind + Laravel 11/PHP 8.1.
- **`.env` is gitignored and untracked** (verified) — but it holds live remote-database credentials, so treat
  it as a secret to rotate if it has ever been shared.
- **Audit DB is SQLite** (`database/audit.sqlite`) — acceptable for dev, but it must be provisioned and
  backed up in production, since audit records are meant to be immutable and durable.
