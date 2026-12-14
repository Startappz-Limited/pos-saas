<?php

use App\Http\Controllers\AbandonedCartController;
use App\Http\Controllers\AlertController;
use App\Http\Controllers\AttributeController;
use App\Http\Controllers\AuditLogController;
use App\Http\Controllers\Baileys\BroadcastController;
use App\Http\Controllers\Baileys\InboxController;
use App\Http\Controllers\Baileys\SessionController;
use App\Http\Controllers\BillingController;
use App\Http\Controllers\BusinessDataController;
use App\Http\Controllers\BusinessIntegrationController;
use App\Http\Controllers\BusinessInviteController;
use App\Http\Controllers\BusinessSettingsController;
use App\Http\Controllers\BusinessSwitchController;
use App\Http\Controllers\CalendarController;
use App\Http\Controllers\CampaignController;
use App\Http\Controllers\CashPayoutController;
use App\Http\Controllers\CashRegisterController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\CreditAccountController;
use App\Http\Controllers\CreditTransactionController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\EcommerceOrderController;
use App\Http\Controllers\ExpenseCategoryController;
use App\Http\Controllers\ExpenseController;
use App\Http\Controllers\InventorySnapshotController;
use App\Http\Controllers\InvitationController;
use App\Http\Controllers\LowStockAlertController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\Platform\BusinessController as PlatformBusinessController;
use App\Http\Controllers\Platform\DashboardController as PlatformDashboardController;
use App\Http\Controllers\Platform\ImpersonationController as PlatformImpersonationController;
use App\Http\Controllers\Platform\PaymentController as PlatformPaymentController;
use App\Http\Controllers\Platform\RoleTemplateController as PlatformRoleTemplateController;
use App\Http\Controllers\PricingRuleController;
use App\Http\Controllers\ProductBarcodeController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\ProductImportController;
use App\Http\Controllers\ProductPurchaseCostController;
use App\Http\Controllers\ProductSyncController;
use App\Http\Controllers\ProductUnitController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\PurchaseOrderController;
use App\Http\Controllers\PurchaseReturnController;
use App\Http\Controllers\RefundController;
use App\Http\Controllers\RefundDueController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\ReturnController;
use App\Http\Controllers\RoleController;
use App\Http\Controllers\SaleController;
use App\Http\Controllers\SaleVoidRequestController;
use App\Http\Controllers\ShopController;
use App\Http\Controllers\ShopMpesaController;
use App\Http\Controllers\SocialAccountController;
use App\Http\Controllers\StockAdjustmentController;
use App\Http\Controllers\StockExpiryController;
use App\Http\Controllers\StockIntakeController;
use App\Http\Controllers\StockLowStockController;
use App\Http\Controllers\StockMovementController;
use App\Http\Controllers\StockQuarantineController;
use App\Http\Controllers\SupplierController;
use App\Http\Controllers\SyncIssueController;
use App\Http\Controllers\TenantFileController;
use App\Http\Controllers\TillPinController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\VatReportController;
use App\Models\User;
use Illuminate\Support\Facades\Route;
use Spatie\Honeypot\ProtectAgainstSpam;

Route::get('/', function () {
    // redirect to ogin
    return redirect()->route('login');
});

Route::get('/dashboard', function () {
    return view('dashboard');
})->middleware(['auth', 'verified', 'business'])->name('dashboard');

// Public signed routes (no auth required)
Route::get('orders/{order:uuid}/invoice', [EcommerceOrderController::class, 'invoicePdf'])
    ->name('orders.invoice-pdf')
    ->middleware('signed');

Route::get('sales/{sale:uuid}/invoice', [SaleController::class, 'invoicePdf'])
    ->name('sales.invoice-pdf')
    ->middleware('signed');

// Re-download link for the statement a customer receives over WhatsApp. Renders
// live, so it always shows what is owed now rather than at the time of sending.
Route::get('credit-accounts/{creditAccount:uuid}/statement-pdf', [CreditAccountController::class, 'outstandingStatementPdf'])
    ->name('credit-accounts.statement-pdf')
    ->middleware('signed');

// Invite links (stage 3): opened signed out, or signed in to any business.
Route::prefix('invitations/{token}')->name('invitations.')->group(function () {
    Route::get('/', [InvitationController::class, 'show'])->name('show');
    Route::get('sign-in', [InvitationController::class, 'signIn'])->middleware('guest')->name('sign-in');
    Route::post('accept', [InvitationController::class, 'accept'])->middleware(['auth', 'throttle:6,1'])->name('accept');
    Route::post('register', [InvitationController::class, 'register'])
        ->middleware(['guest', 'throttle:6,1', ProtectAgainstSpam::class])->name('register');
});

// A business's export download and cancelling its closure (stage 3): they work
// while the business is closing and can't be opened; owners of it only.
Route::middleware('auth')->group(function () {
    Route::get('business/exports/{export}/download', [BusinessDataController::class, 'download'])
        ->middleware('signed')->name('business.exports.download');
    Route::post('business-closures/{closure:uuid}/cancel', [BusinessDataController::class, 'cancelClosure'])
        ->name('business.closure.cancel');
});

// The business picker, switcher and default business (stage 3): reachable
// with no business chosen, so outside the `business` middleware.
Route::middleware('auth')->prefix('businesses')->name('businesses.')->group(function () {
    Route::get('/', [BusinessSwitchController::class, 'index'])->name('index');
    Route::get('{business:uuid}/open', [BusinessSwitchController::class, 'open'])->middleware('signed')->name('open');
    Route::post('{business:uuid}/switch', [BusinessSwitchController::class, 'switch'])->name('switch');
    Route::post('{business:uuid}/default', [BusinessSwitchController::class, 'makeDefault'])->name('default');
});

Route::middleware(['auth', 'business'])->group(function () {
    // Private business files (stage 1c): WhatsApp media, profile photos.
    Route::get('files/{path}', TenantFileController::class)->where('path', '.*')->name('tenant-files.show');

    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
    // Till PIN for signing in on an offline till (Phase 7).
    Route::put('/profile/till-pin', [TillPinController::class, 'update'])->middleware('throttle:10,1')->name('profile.till-pin.update');

    // User Management Routes
    // Adding a user is the invite flow (Phase 6); there is no create/store with a password.
    Route::get('users/create', fn () => redirect()->route('invites.index'))->name('users.create')->middleware('can:create,'.User::class);
    Route::resource('users', UserController::class)->except(['create', 'store']);
    Route::post('users/{user}/activate', [UserController::class, 'activate'])->name('users.activate');
    Route::post('users/{user}/deactivate', [UserController::class, 'deactivate'])->name('users.deactivate');
    Route::post('users/{user}/suspend', [UserController::class, 'suspend'])->name('users.suspend');
    Route::delete('users/{user}/till-pin', [TillPinController::class, 'reset'])->name('users.till-pin.reset');
    Route::post('users/{user}/till-pin/unlock', [TillPinController::class, 'unlock'])->name('users.till-pin.unlock');

    // Till sync review (Phase 7): what the tills' pushes turned up.
    Route::get('sync-issues', [SyncIssueController::class, 'index'])->name('sync-issues.index');
    Route::post('sync-issues/{syncIssue:uuid}/resolve', [SyncIssueController::class, 'resolve'])->name('sync-issues.resolve');
    Route::post('sync-issues/{syncIssue:uuid}/merge', [SyncIssueController::class, 'merge'])->name('sync-issues.merge');
    // Held till items (stage 10, step 5c).
    Route::post('sync-issues/{syncIssue:uuid}/accept', [SyncIssueController::class, 'accept'])->name('sync-issues.accept')->middleware('throttle:10,1');
    Route::post('sync-issues/{syncIssue:uuid}/discard', [SyncIssueController::class, 'discard'])->name('sync-issues.discard')->middleware('throttle:10,1');
    Route::post('sync-issues/{syncIssue:uuid}/rerung', [SyncIssueController::class, 'rerung'])->name('sync-issues.rerung')->middleware('throttle:10,1');

    // The business's data: exports and closure (stage 3; owners only).
    Route::get('business/integrations', [BusinessIntegrationController::class, 'edit'])->name('business.integrations.edit');
    Route::put('business/integrations/{type}', [BusinessIntegrationController::class, 'update'])->middleware('throttle:20,1')->name('business.integrations.update');
    Route::delete('business/integrations/{type}', [BusinessIntegrationController::class, 'destroy'])->name('business.integrations.destroy');
    Route::get('billing', [BillingController::class, 'show'])->name('billing.show');
    Route::post('billing/pay', [BillingController::class, 'pay'])->middleware('throttle:10,1')->name('billing.pay');
    Route::post('billing/ai-topup', [BillingController::class, 'topUp'])->middleware('throttle:10,1')->name('billing.ai-topup');
    Route::post('billing/shops', [BillingController::class, 'shops'])->name('billing.shops');
    Route::post('billing/plan', [BillingController::class, 'plan'])->name('billing.plan');
    Route::post('billing/payments/{payment:uuid}/check', [BillingController::class, 'check'])->middleware('throttle:20,1')->name('billing.payments.check');
    Route::get('business/settings', [BusinessSettingsController::class, 'edit'])->name('business.settings.edit');
    Route::put('business/settings', [BusinessSettingsController::class, 'update'])->name('business.settings.update');
    Route::get('business/data', [BusinessDataController::class, 'index'])->name('business.data');
    Route::post('business/exports', [BusinessDataController::class, 'export'])->name('business.exports.store');
    Route::post('business/closure/code', [BusinessDataController::class, 'closureCode'])->middleware('throttle:5,1')->name('business.closure.code');
    Route::post('business/closure', [BusinessDataController::class, 'close'])->middleware('throttle:10,1')->name('business.closure.confirm');
    Route::post('business/handover/code', [BusinessDataController::class, 'handoverCode'])->middleware('throttle:5,1')->name('business.handover.code');
    Route::post('business/handover', [BusinessDataController::class, 'handover'])->middleware('throttle:10,1')->name('business.handover.confirm');

    // Invitations to the business (stage 3).
    Route::get('invites', [BusinessInviteController::class, 'index'])->name('invites.index');
    Route::post('invites', [BusinessInviteController::class, 'store'])->name('invites.store');
    Route::post('invites/{invite:uuid}/resend', [BusinessInviteController::class, 'resend'])->name('invites.resend');
    Route::patch('invites/{invite:uuid}/role', [BusinessInviteController::class, 'changeRole'])->name('invites.role');
    Route::delete('invites/{invite:uuid}', [BusinessInviteController::class, 'destroy'])->name('invites.destroy');

    // Role Management Routes
    // Honeypot on the role forms (Phase 5; GET requests aren't checked).
    Route::resource('roles', RoleController::class)->middleware(ProtectAgainstSpam::class);
    Route::get('roles/{role}/permissions', [RoleController::class, 'permissions'])->name('roles.permissions');
    Route::put('roles/{role}/permissions', [RoleController::class, 'updatePermissions'])->middleware(ProtectAgainstSpam::class)->name('roles.updatePermissions');
    Route::post('roles/{role}/reset', [RoleController::class, 'reset'])->middleware(ProtectAgainstSpam::class)->name('roles.reset');
    Route::patch('roles/{role}/active', [RoleController::class, 'setActive'])->middleware(ProtectAgainstSpam::class)->name('roles.active');

    // Shop Management Routes
    Route::post('shops/test-integration', [ShopController::class, 'testIntegration'])->name('shops.testIntegration');
    Route::get('shops/{shop}/mpesa', [ShopMpesaController::class, 'edit'])->name('shops.mpesa.edit');
    Route::put('shops/{shop}/mpesa', [ShopMpesaController::class, 'update'])->middleware('throttle:10,1')->name('shops.mpesa.update');
    Route::resource('shops', ShopController::class);
    Route::post('shops/{shop}/activate', [ShopController::class, 'activate'])->name('shops.activate');
    Route::post('shops/{shop}/deactivate', [ShopController::class, 'deactivate'])->name('shops.deactivate');
    Route::post('shops/{shop}/suspend', [ShopController::class, 'suspend'])->name('shops.suspend');
    Route::get('shops/{shop}/users', [ShopController::class, 'users'])->name('shops.users');
    Route::put('shops/{shop}/users', [ShopController::class, 'updateUsers'])->name('shops.updateUsers');

    // Category Management Routes
    Route::resource('categories', CategoryController::class);
    Route::get('categories/tree/view', [CategoryController::class, 'tree'])->name('categories.tree');
    Route::post('categories/{category}/activate', [CategoryController::class, 'activate'])->name('categories.activate');
    Route::post('categories/{category}/deactivate', [CategoryController::class, 'deactivate'])->name('categories.deactivate');

    // Attribute Management Routes
    Route::resource('attributes', AttributeController::class);
    Route::post('attributes/{attribute}/activate', [AttributeController::class, 'activate'])->name('attributes.activate');
    Route::post('attributes/{attribute}/deactivate', [AttributeController::class, 'deactivate'])->name('attributes.deactivate');

    // Purchase Cost Routes — registered before the products resource so the
    // literal path is not swallowed by the products/{product} show route.
    // Authorized by ProductPolicy::setCost in the controller, matching how
    // every other route in this file gates access.
    Route::get('products/purchase-costs', [ProductPurchaseCostController::class, 'index'])
        ->name('products.purchase-costs.index');
    Route::put('products/purchase-costs', [ProductPurchaseCostController::class, 'update'])
        ->name('products.purchase-costs.update');

    // Product Management Routes
    Route::get('products/import', [ProductImportController::class, 'create'])->name('products.import.create');
    Route::get('products/import/template', [ProductImportController::class, 'template'])->name('products.import.template');
    Route::post('products/import', [ProductImportController::class, 'store'])->middleware(['throttle:10,1', ProtectAgainstSpam::class])->name('products.import.store');
    // A file holding products that already exist is confirmed first.
    Route::get('products/import/confirm', [ProductImportController::class, 'confirm'])->name('products.import.confirm');
    Route::post('products/import/confirm', [ProductImportController::class, 'decide'])->middleware(['throttle:10,1', ProtectAgainstSpam::class])->name('products.import.decide');
    Route::resource('products', ProductController::class);
    // The units a product's variations are sold and bought in (stage 11, step 2).
    Route::get('products/{product}/units', [ProductUnitController::class, 'index'])->name('products.units.index');
    Route::post('products/{product}/units', [ProductUnitController::class, 'store'])->name('products.units.store');
    Route::put('products/{product}/units/{unit:uuid}', [ProductUnitController::class, 'update'])->withoutScopedBindings()->name('products.units.update');
    Route::delete('products/{product}/units/{unit:uuid}', [ProductUnitController::class, 'destroy'])->withoutScopedBindings()->name('products.units.destroy');
    Route::put('products/{product}/units/{unit:uuid}/shop-price', [ProductUnitController::class, 'shopPrice'])->withoutScopedBindings()->name('products.units.shop-price');

    // A product barcode waiting for a unit: assign it to one of the product's units, or drop it (stage 11, step 7).
    Route::post('products/{product}/barcodes/{waitingBarcode:uuid}/assign', [ProductBarcodeController::class, 'assign'])->withoutScopedBindings()->name('products.barcodes.assign');
    Route::post('products/{product}/barcodes/{waitingBarcode:uuid}/drop', [ProductBarcodeController::class, 'drop'])->withoutScopedBindings()->name('products.barcodes.drop');
    Route::get('products/low-stock/list', [ProductController::class, 'lowStock'])->name('products.lowStock');
    Route::post('products/{product}/activate', [ProductController::class, 'activate'])->name('products.activate');
    Route::post('products/{product}/deactivate', [ProductController::class, 'deactivate'])->name('products.deactivate');

    // Product E-commerce Sync Routes
    Route::post('products/sync/initiate', [ProductSyncController::class, 'initiate'])->name('products.sync.initiate');
    Route::post('products/{product}/sync', [ProductSyncController::class, 'syncSingle'])->name('products.sync.single');

    // Pricing Management Routes
    Route::resource('pricing-rules', PricingRuleController::class);
    Route::get('pricing-rules/expired/list', [PricingRuleController::class, 'expired'])->name('pricing-rules.expired');
    Route::get('pricing-rules/upcoming/list', [PricingRuleController::class, 'upcoming'])->name('pricing-rules.upcoming');
    Route::post('pricing-rules/{pricingRule}/activate', [PricingRuleController::class, 'activate'])->name('pricing-rules.activate');
    Route::post('pricing-rules/{pricingRule}/deactivate', [PricingRuleController::class, 'deactivate'])->name('pricing-rules.deactivate');

    // Supplier Management Routes
    Route::resource('suppliers', SupplierController::class);
    Route::get('suppliers/top/list', [SupplierController::class, 'topSuppliers'])->name('suppliers.top');
    Route::get('suppliers/credit-alerts/list', [SupplierController::class, 'creditLimitAlerts'])->name('suppliers.creditAlerts');
    Route::post('suppliers/{supplier}/activate', [SupplierController::class, 'activate'])->name('suppliers.activate');
    Route::post('suppliers/{supplier}/deactivate', [SupplierController::class, 'deactivate'])->name('suppliers.deactivate');
    Route::post('suppliers/{supplier}/suspend', [SupplierController::class, 'suspend'])->name('suppliers.suspend');
    Route::post('suppliers/{supplier}/blacklist', [SupplierController::class, 'blacklist'])->name('suppliers.blacklist');

    // Purchase Order Management Routes
    Route::resource('purchase-orders', PurchaseOrderController::class);
    Route::get('purchase-orders/pending/list', [PurchaseOrderController::class, 'pending'])->name('purchase-orders.pending');
    Route::get('purchase-orders/overdue/list', [PurchaseOrderController::class, 'overdue'])->name('purchase-orders.overdue');
    Route::post('purchase-orders/{purchase_order}/submit-for-approval', [PurchaseOrderController::class, 'submitForApproval'])->name('purchase-orders.submitForApproval');
    Route::post('purchase-orders/{purchase_order}/submit-approve-and-mark-ordered', [PurchaseOrderController::class, 'submitApproveAndMarkAsOrdered'])->name('purchase-orders.submitApproveAndMarkAsOrdered');
    Route::post('purchase-orders/{purchase_order}/approve', [PurchaseOrderController::class, 'approve'])->name('purchase-orders.approve');
    Route::post('purchase-orders/{purchase_order}/approve-and-mark-ordered', [PurchaseOrderController::class, 'approveAndMarkAsOrdered'])->name('purchase-orders.approveAndMarkAsOrdered');
    Route::post('purchase-orders/{purchase_order}/mark-ordered', [PurchaseOrderController::class, 'markAsOrdered'])->name('purchase-orders.markAsOrdered');
    Route::post('purchase-orders/{purchase_order}/cancel', [PurchaseOrderController::class, 'cancel'])->name('purchase-orders.cancel');

    // Purchase Return Management Routes
    Route::resource('purchase-returns', PurchaseReturnController::class);
    Route::post('purchase-returns/{purchase_return}/approve', [PurchaseReturnController::class, 'approve'])->name('purchase-returns.approve');
    Route::post('purchase-returns/{purchase_return}/approve-and-ship', [PurchaseReturnController::class, 'approveAndShip'])->name('purchase-returns.approveAndShip');
    Route::post('purchase-returns/{purchase_return}/ship', [PurchaseReturnController::class, 'ship'])->name('purchase-returns.ship');
    Route::post('purchase-returns/{purchase_return}/complete', [PurchaseReturnController::class, 'complete'])->name('purchase-returns.complete');
    Route::post('purchase-returns/{purchase_return}/cancel', [PurchaseReturnController::class, 'cancel'])->name('purchase-returns.cancel');

    // Stock Intake Management Routes
    Route::resource('stock-intakes', StockIntakeController::class);
    Route::get('stock-intakes/pending/list', [StockIntakeController::class, 'pending'])->name('stock-intakes.pending');
    Route::get('stock-intakes/quality-issues/list', [StockIntakeController::class, 'qualityIssues'])->name('stock-intakes.qualityIssues');
    Route::post('stock-intakes/{stock_intake}/complete', [StockIntakeController::class, 'complete'])->name('stock-intakes.complete');
    Route::post('stock-intakes/{stock_intake}/cancel', [StockIntakeController::class, 'cancel'])->name('stock-intakes.cancel');

    // Inventory Tracking Routes
    Route::resource('inventory-snapshots', InventorySnapshotController::class)->only(['index', 'show']);
    Route::post('inventory-snapshots/generate', [InventorySnapshotController::class, 'generate'])->name('inventory-snapshots.generate');
    Route::get('inventory-snapshots/report/valuation', [InventorySnapshotController::class, 'valuationReport'])->name('inventory-snapshots.valuationReport');

    // Stock Movement Routes
    Route::resource('stock-movements', StockMovementController::class)->only(['index', 'show', 'store']);
    Route::get('stock-movements/additions/list', [StockMovementController::class, 'additions'])->name('stock-movements.additions');
    Route::get('stock-movements/deductions/list', [StockMovementController::class, 'deductions'])->name('stock-movements.deductions');
    Route::get('stock-movements/stats/report', [StockMovementController::class, 'stats'])->name('stock-movements.stats');

    // Low Stock Alert Routes
    Route::resource('low-stock-alerts', LowStockAlertController::class)->only(['index', 'show']);
    Route::post('low-stock-alerts/check', [LowStockAlertController::class, 'checkLevels'])->name('low-stock-alerts.check');
    Route::post('low-stock-alerts/{low_stock_alert}/acknowledge', [LowStockAlertController::class, 'acknowledge'])->name('low-stock-alerts.acknowledge');
    Route::post('low-stock-alerts/{low_stock_alert}/resolve', [LowStockAlertController::class, 'resolve'])->name('low-stock-alerts.resolve');
    Route::post('low-stock-alerts/{low_stock_alert}/ignore', [LowStockAlertController::class, 'ignore'])->name('low-stock-alerts.ignore');
    Route::get('low-stock-alerts/pending/list', [LowStockAlertController::class, 'pending'])->name('low-stock-alerts.pending');
    Route::get('low-stock-alerts/active/list', [LowStockAlertController::class, 'active'])->name('low-stock-alerts.active');

    // Customer Management Routes
    Route::resource('customers', CustomerController::class);
    Route::post('customers/{customer}/activate', [CustomerController::class, 'activate'])->name('customers.activate');
    Route::post('customers/{customer}/deactivate', [CustomerController::class, 'deactivate'])->name('customers.deactivate');
    Route::get('customers/{customer}/purchases', [CustomerController::class, 'purchases'])->name('customers.purchases');
    Route::get('customers/{customer}/purchases/pdf', [CustomerController::class, 'purchasesPdf'])->name('customers.purchases.pdf');
    Route::get('customers/credit-alerts/list', [CustomerController::class, 'creditAlerts'])->name('customers.creditAlerts');

    // Cash Register Routes (UUID-secured)
    Route::get('cash-registers', [CashRegisterController::class, 'index'])->name('cash-registers.index');
    Route::get('cash-registers/open', [CashRegisterController::class, 'open'])->name('cash-registers.open');
    Route::post('cash-registers', [CashRegisterController::class, 'store'])->name('cash-registers.store')->middleware('throttle:10,1');
    Route::get('cash-registers/{cashRegister:uuid}', [CashRegisterController::class, 'show'])->name('cash-registers.show');
    Route::get('cash-registers/{cashRegister:uuid}/close', [CashRegisterController::class, 'closeForm'])->name('cash-registers.close-form');
    Route::post('cash-registers/{cashRegister:uuid}/close', [CashRegisterController::class, 'close'])->name('cash-registers.close')->middleware('throttle:5,1');
    // Cash out of a session, and refunds owed after voids (stage 10, step 4).
    Route::post('cash-registers/{cashRegister:uuid}/payouts', [CashPayoutController::class, 'store'])->name('cash-registers.payouts.store')->middleware('throttle:10,1');
    Route::get('refunds-due', [RefundDueController::class, 'index'])->name('refunds-due.index');
    Route::post('refunds-due/{refundDue}/pay', [RefundDueController::class, 'pay'])->name('refunds-due.pay')->middleware('throttle:10,1');
    Route::post('sales/{sale:uuid}/refunds-due', [RefundDueController::class, 'storeForSale'])->name('sales.refunds-due.store')->middleware('throttle:10,1');

    // Sales & Transactions Routes (UUID-secured, rate-limited)
    Route::get('sales', [SaleController::class, 'index'])->name('sales.index');
    Route::get('sales/create', [SaleController::class, 'create'])->name('sales.create');
    Route::get('pos', [SaleController::class, 'pos'])->name('pos.index');
    Route::post('sales', [SaleController::class, 'store'])->name('sales.store')->middleware('throttle:20,1');
    // The expected prices of a cart, before the sale is taken (stage 11b, step 1): the till takes its prices from here.
    Route::post('pos/quote', [SaleController::class, 'quote'])->name('pos.quote')->middleware('throttle:60,1');
    Route::post('sales/sale-sources', [SaleController::class, 'storeSaleSource'])->name('sales.storeSaleSource');

    // E-Commerce Orders Routes
    Route::get('ecommerce-orders', [EcommerceOrderController::class, 'index'])->name('ecommerce-orders.index');
    Route::post('ecommerce-orders/refresh', [EcommerceOrderController::class, 'refresh'])->name('ecommerce-orders.refresh');
    Route::get('ecommerce-orders/{order:uuid}', [EcommerceOrderController::class, 'show'])->name('ecommerce-orders.show');
    Route::post('ecommerce-orders/{order:uuid}/status', [EcommerceOrderController::class, 'updateStatus'])->name('ecommerce-orders.updateStatus');
    Route::get('ecommerce-orders/{order:uuid}/convert', [EcommerceOrderController::class, 'convertToSale'])->name('ecommerce-orders.convert');
    Route::post('ecommerce-orders/{order:uuid}/convert', [EcommerceOrderController::class, 'storeConversion'])->name('ecommerce-orders.storeConversion');
    Route::post('ecommerce-orders/{order:uuid}/notes', [EcommerceOrderController::class, 'storeNote'])->name('ecommerce-orders.storeNote');
    Route::post('ecommerce-orders/{order:uuid}/reminders', [EcommerceOrderController::class, 'storeReminder'])->name('ecommerce-orders.storeReminder');
    Route::post('ecommerce-orders/{order:uuid}/reminders/{alert}/resolve', [EcommerceOrderController::class, 'resolveReminder'])->name('ecommerce-orders.resolveReminder');

    // Abandoned Carts (website carts from the Abandoned Cart Recovery plugin)
    Route::get('abandoned-carts', [AbandonedCartController::class, 'index'])->name('abandoned-carts.index');
    Route::get('abandoned-carts/{abandonedCart:uuid}', [AbandonedCartController::class, 'show'])->name('abandoned-carts.show');
    Route::post('abandoned-carts/{abandonedCart:uuid}', [AbandonedCartController::class, 'update'])->name('abandoned-carts.update');
    Route::post('abandoned-carts/{abandonedCart:uuid}/notes', [AbandonedCartController::class, 'storeNote'])->name('abandoned-carts.storeNote');
    Route::post('abandoned-carts/{abandonedCart:uuid}/reminders', [AbandonedCartController::class, 'storeReminder'])->name('abandoned-carts.storeReminder');
    Route::post('abandoned-carts/{abandonedCart:uuid}/reminders/{alert:uuid}/resolve', [AbandonedCartController::class, 'resolveReminder'])->name('abandoned-carts.resolveReminder');
    Route::post('abandoned-carts/{abandonedCart:uuid}/whatsapp', [AbandonedCartController::class, 'sendWhatsApp'])->name('abandoned-carts.whatsapp')->middleware('throttle:20,1');
    Route::post('abandoned-carts/{abandonedCart:uuid}/convert', [AbandonedCartController::class, 'convert'])->name('abandoned-carts.convert')->middleware('throttle:20,1');
    Route::post('abandoned-carts/{abandonedCart:uuid}/opt-out', [AbandonedCartController::class, 'optOut'])->name('abandoned-carts.optOut');
    Route::post('sales/delivery-companies', [SaleController::class, 'storeDeliveryCompany'])->name('sales.storeDeliveryCompany');
    // A deleted sale opens for holders of sales.view-all, with a banner (stage 10, step 5).
    Route::get('sales/{sale:uuid}', [SaleController::class, 'show'])->name('sales.show')->withTrashed();
    Route::get('sales/{sale:uuid}/receipt', [SaleController::class, 'receipt'])->name('sales.receipt');
    Route::get('sales/{sale:uuid}/edit', [SaleController::class, 'edit'])->name('sales.edit');
    Route::put('sales/{sale:uuid}', [SaleController::class, 'update'])->name('sales.update');
    Route::delete('sales/{sale:uuid}', [SaleController::class, 'destroy'])->name('sales.destroy');
    Route::get('sales/pending/list', [SaleController::class, 'pending'])->name('sales.pending');
    Route::get('sales/completed/list', [SaleController::class, 'completed'])->name('sales.completed');
    Route::post('sales/{sale:uuid}/complete', [SaleController::class, 'complete'])->name('sales.complete');
    Route::post('sales/{sale:uuid}/void', [SaleController::class, 'void'])->name('sales.void')->middleware('throttle:5,1');
    // Void requests: asked by someone without sales.void, settled by someone with it (stage 10, step 2).
    Route::post('sales/{sale:uuid}/void-requests', [SaleVoidRequestController::class, 'store'])->name('sales.void-requests.store')->middleware('throttle:5,1');
    Route::get('void-requests', [SaleVoidRequestController::class, 'index'])->name('void-requests.index');
    Route::post('void-requests/{voidRequest}/approve', [SaleVoidRequestController::class, 'approve'])->name('void-requests.approve')->middleware('throttle:5,1');
    Route::post('void-requests/{voidRequest}/reject', [SaleVoidRequestController::class, 'reject'])->name('void-requests.reject');
    Route::post('void-requests/{voidRequest}/cancel', [SaleVoidRequestController::class, 'cancel'])->name('void-requests.cancel');
    Route::post('sales/{sale:uuid}/collect-payment', [SaleController::class, 'collectPayment'])->name('sales.collectPayment');
    Route::get('sales/{sale:uuid}/payments', [SaleController::class, 'getPayments'])->name('sales.getPayments');
    Route::get('sales/report/daily', [SaleController::class, 'dailyReport'])->name('sales.dailyReport');
    Route::get('sales/report/profit', [SaleController::class, 'profitReport'])->name('sales.profitReport');

    // Payment Routes — read/report only, over `sale_payments` (the table the sale
    // flow actually writes). The old `payments` table is unused scaffolding; its
    // store/pending/verify/void routes were removed because sale_payments has no
    // status/verification columns and payments are created via the sale flow
    // (sales.collectPayment), not standalone. See .claude/skills/pos-domain-rules.
    Route::get('payments', [PaymentController::class, 'index'])->name('payments.index');
    Route::get('payments/report/daily', [PaymentController::class, 'dailyReport'])->name('payments.dailyReport');
    Route::get('payments/report/methods', [PaymentController::class, 'methodsReport'])->name('payments.methodsReport');
    Route::get('payments/{payment}', [PaymentController::class, 'show'])->name('payments.show');

    // Credit Account Routes
    Route::resource('credit-accounts', CreditAccountController::class);
    Route::get('credit-accounts/{creditAccount}/transactions', [CreditAccountController::class, 'transactions'])->name('credit-accounts.transactions');
    Route::get('credit-accounts/{creditAccount}/statement', [CreditAccountController::class, 'statement'])->name('credit-accounts.statement');
    Route::get('credit-accounts/{creditAccount}/statement/pdf', [CreditAccountController::class, 'statementPdf'])->name('credit-accounts.statement.pdf');
    Route::post('credit-accounts/{creditAccount}/send-statement', [CreditAccountController::class, 'sendStatement'])->name('credit-accounts.sendStatement');
    Route::post('credit-accounts/{creditAccount}/suspend', [CreditAccountController::class, 'suspend'])->name('credit-accounts.suspend');
    Route::post('credit-accounts/{creditAccount}/reactivate', [CreditAccountController::class, 'reactivate'])->name('credit-accounts.reactivate');
    Route::post('credit-accounts/{creditAccount}/adjust-limit', [CreditAccountController::class, 'adjustLimit'])->name('credit-accounts.adjustLimit');
    Route::get('credit-accounts/overdue/list', [CreditAccountController::class, 'overdue'])->name('credit-accounts.overdue');
    Route::get('credit-accounts/report/aging', [CreditAccountController::class, 'agingReport'])->name('credit-accounts.agingReport');

    // Credit Transaction Routes
    Route::resource('credit-transactions', CreditTransactionController::class)->only(['index', 'show', 'store']);
    Route::get('credit-transactions/overdue/list', [CreditTransactionController::class, 'overdue'])->name('credit-transactions.overdue');
    Route::get('credit-transactions/customer/{customer}', [CreditTransactionController::class, 'byCustomer'])->name('credit-transactions.byCustomer');

    // Expense Category Routes
    Route::resource('expense-categories', ExpenseCategoryController::class);
    Route::get('expense-categories/{expenseCategory}/children', [ExpenseCategoryController::class, 'children'])->name('expense-categories.children');
    Route::get('expense-categories/{expenseCategory}/hierarchy', [ExpenseCategoryController::class, 'hierarchy'])->name('expense-categories.hierarchy');
    Route::post('expense-categories/{expenseCategory}/configure-shop', [ExpenseCategoryController::class, 'configureShop'])->name('expense-categories.configureShop');
    Route::get('expense-categories/report/budget', [ExpenseCategoryController::class, 'budgetReport'])->name('expense-categories.budgetReport');

    // Expense Routes
    Route::resource('expenses', ExpenseController::class);
    Route::post('expenses/{expense}/submit', [ExpenseController::class, 'submit'])->name('expenses.submit');
    Route::post('expenses/{expense}/approve', [ExpenseController::class, 'approve'])->name('expenses.approve');
    Route::post('expenses/{expense}/reject', [ExpenseController::class, 'reject'])->name('expenses.reject');
    Route::post('expenses/{expense}/mark-paid', [ExpenseController::class, 'markPaid'])->name('expenses.markPaid');
    Route::post('expenses/{expense}/settle-from-register', [ExpenseController::class, 'settleFromRegister'])->name('expenses.settleFromRegister');
    Route::get('expenses/pending/list', [ExpenseController::class, 'pending'])->name('expenses.pending');
    Route::get('expenses/recurring/list', [ExpenseController::class, 'recurring'])->name('expenses.recurring');
    Route::get('expenses/report/summary', [ExpenseController::class, 'summary'])->name('expenses.summary');
    Route::get('expenses/report/by-category', [ExpenseController::class, 'byCategory'])->name('expenses.byCategory');

    // Campaign Routes, with social accounts: the Marketing feature of the plan (Phase 4)
    Route::middleware('feature:marketing')->group(function () {
        Route::resource('campaigns', CampaignController::class);
        Route::post('campaigns/{campaign}/start', [CampaignController::class, 'start'])->name('campaigns.start');
        Route::post('campaigns/{campaign}/pause', [CampaignController::class, 'pause'])->name('campaigns.pause');
        Route::post('campaigns/{campaign}/complete', [CampaignController::class, 'complete'])->name('campaigns.complete');
        Route::get('campaigns/{campaign}/metrics', [CampaignController::class, 'metrics'])->name('campaigns.metrics');
        Route::get('campaigns/{campaign}/roi', [CampaignController::class, 'roi'])->name('campaigns.roi');
        Route::get('campaigns/active/list', [CampaignController::class, 'active'])->name('campaigns.active');
        Route::get('campaigns/report/performance', [CampaignController::class, 'performance'])->name('campaigns.performance');
        Route::get('campaigns/report/by-channel', [CampaignController::class, 'byChannel'])->name('campaigns.byChannel');
        Route::post('campaigns/{campaign}/generate-content', [CampaignController::class, 'generateContent'])->name('campaigns.generateContent');
        Route::post('campaigns/{campaign}/posts', [CampaignController::class, 'storePost'])->name('campaigns.posts.store');
        Route::post('campaigns/{campaign}/posts/{post}/publish', [CampaignController::class, 'publishPost'])->name('campaigns.posts.publish');

        // Social Accounts (Facebook, Instagram, Meta Ads, Google Ads)
        Route::resource('social-accounts', SocialAccountController::class);
    });

    // Baileys (unofficial WhatsApp via Chatway Gateway)
    // NOTE: kept entirely separate from the official WhatsApp Cloud API channel.
    Route::prefix('baileys')->name('baileys.')->middleware('feature:whatsapp')->group(function () {
        Route::get('sessions', [SessionController::class, 'index'])->name('sessions.index');
        Route::get('sessions/create', [SessionController::class, 'create'])->name('sessions.create');
        Route::post('sessions', [SessionController::class, 'store'])->name('sessions.store');
        Route::get('sessions/{session:uuid}', [SessionController::class, 'show'])->name('sessions.show');
        Route::delete('sessions/{session:uuid}', [SessionController::class, 'destroy'])->name('sessions.destroy');

        // Per-shop switches for the automatic sale messages (master + per channel).
        // Covers the official Cloud API receipt too, not just Baileys — it lives
        // here because this is the screen the switches are presented on.
        Route::post('automation/{shop}/sale-notifications', [SessionController::class, 'toggleSaleNotifications'])
            ->name('automation.saleNotifications');

        Route::get('inbox', [InboxController::class, 'index'])->name('inbox.index');
        Route::post('inbox/start/{session:uuid}', [InboxController::class, 'startChat'])->name('inbox.start');
        Route::post('inbox/{chat}/map', [InboxController::class, 'mapChat'])->name('inbox.map');
        Route::post('inbox/{chat}/send', [InboxController::class, 'send'])->name('inbox.send');
        Route::post('inbox/{chat}/send-media', [InboxController::class, 'sendMedia'])->name('inbox.sendMedia');
        Route::get('inbox/{chat}/stream', [InboxController::class, 'stream'])->name('inbox.stream');

        Route::get('broadcast', [BroadcastController::class, 'show'])->name('broadcast.show');
        Route::post('broadcast/{session:uuid}/group', [BroadcastController::class, 'postToGroup'])->name('broadcast.group');
        Route::post('broadcast/{session:uuid}/status', [BroadcastController::class, 'updateStatus'])->name('broadcast.status');
    });

    // Calendar Routes
    Route::get('calendar', [CalendarController::class, 'index'])->name('calendar.index');
    Route::get('calendar/events', [CalendarController::class, 'events'])->name('calendar.events');

    // Alert & Notification Routes
    Route::resource('alerts', AlertController::class)->only(['index', 'show', 'store']);
    Route::post('alerts/{alert}/resolve', [AlertController::class, 'resolve'])->name('alerts.resolve');
    Route::post('alerts/{alert}/mark-read', [AlertController::class, 'markRead'])->name('alerts.markRead');
    Route::post('alerts/mark-all-read', [AlertController::class, 'markAllRead'])->name('alerts.markAllRead');
    Route::get('alerts/unread/count', [AlertController::class, 'unreadCount'])->name('alerts.unreadCount');
    Route::get('alerts/unresolved/list', [AlertController::class, 'unresolved'])->name('alerts.unresolved');

    // Dashboard Routes
    Route::get('dashboard', [DashboardController::class, 'index'])->name('dashboard');

    // In-app notifications: approval requests, reminders and outcomes (stage 10).
    Route::get('notifications/{notification}/open', [NotificationController::class, 'open'])->name('notifications.open');
    Route::post('notifications/read-all', [NotificationController::class, 'readAll'])->name('notifications.read-all');
    Route::post('dashboard/widgets', [DashboardController::class, 'addWidget'])->name('dashboard.addWidget');
    Route::put('dashboard/widgets/{widget}', [DashboardController::class, 'updateWidget'])->name('dashboard.updateWidget');
    Route::delete('dashboard/widgets/{widget}', [DashboardController::class, 'removeWidget'])->name('dashboard.removeWidget');
    Route::post('dashboard/widgets/reorder', [DashboardController::class, 'reorderWidgets'])->name('dashboard.reorderWidgets');
    Route::get('dashboard/widgets/{widget}/data', [DashboardController::class, 'widgetData'])->name('dashboard.widgetData');

    // Report Routes
    // Declared before the resource so "reports/vat" is not swallowed by
    // reports/{report}.
    Route::get('reports/vat', [VatReportController::class, 'index'])->name('reports.vat');
    Route::get('reports/vat/export', [VatReportController::class, 'export'])->name('reports.vat.export');
    Route::resource('reports', ReportController::class);
    Route::post('reports/{report}/run', [ReportController::class, 'run'])->name('reports.run');
    Route::post('reports/{report}/schedule', [ReportController::class, 'schedule'])->name('reports.schedule');
    Route::post('reports/{report}/export', [ReportController::class, 'export'])->name('reports.export');
    Route::get('reports/types/list', [ReportController::class, 'types'])->name('reports.types');
    Route::get('reports/exports/list', [ReportController::class, 'exports'])->name('reports.exports');
    Route::get('reports/exports/{export}/download', [ReportController::class, 'download'])->name('reports.download');

    // Audit Log Routes
    Route::resource('audit-logs', AuditLogController::class)->only(['index', 'show']);
    Route::get('audit-logs/model/{type}/{id}', [AuditLogController::class, 'forModel'])->name('audit-logs.forModel');
    Route::get('audit-logs/user/{user}', [AuditLogController::class, 'forUser'])->name('audit-logs.forUser');
    Route::post('audit-logs/export', [AuditLogController::class, 'export'])->name('audit-logs.export');

    // Returns & Refunds Routes
    Route::resource('returns', ReturnController::class);
    Route::post('returns/{return}/approve', [ReturnController::class, 'approve'])->name('returns.approve');
    Route::post('returns/{return}/reject', [ReturnController::class, 'reject'])->name('returns.reject');
    Route::post('returns/{return}/receive', [ReturnController::class, 'receive'])->name('returns.receive');
    Route::post('returns/{return}/inspect', [ReturnController::class, 'inspect'])->name('returns.inspect');
    Route::get('returns/sale/{sale}', [ReturnController::class, 'forSale'])->name('returns.forSale');

    Route::resource('refunds', RefundController::class)->only(['index', 'show', 'store']);
    Route::post('refunds/{refund}/process', [RefundController::class, 'process'])->name('refunds.process');

    // NOTE: FIFO costing routes were removed — `cost_layers`/`cost_allocations` are
    // unused scaffolding (nothing writes them) and CostLayerController was empty, so
    // all three routes threw at runtime. COGS is the product's current cost_price
    // snapshotted onto sale_items at sale time. See .claude/skills/pos-domain-rules.

    // Stock Adjustment Routes
    // No destroy: an adjustment is cancelled and keeps its number (stage 10, step 1g).
    Route::resource('stock-adjustments', StockAdjustmentController::class)->except('destroy');
    Route::post('stock-adjustments/{stockAdjustment}/cancel', [StockAdjustmentController::class, 'cancel'])->name('stock-adjustments.cancel');
    Route::post('stock-adjustments/{stockAdjustment}/approve', [StockAdjustmentController::class, 'approve'])->name('stock-adjustments.approve');
    // Quarantined stock (stage 11, quarantine policy): inspect, verify a batch and expiry, release for sale.
    Route::get('stock-quarantine', [StockQuarantineController::class, 'index'])->name('stock-quarantine.index');
    Route::post('stock-quarantine/{costLayer:uuid}/verify', [StockQuarantineController::class, 'verify'])->name('stock-quarantine.verify');
    Route::post('stock-quarantine/{costLayer:uuid}/release', [StockQuarantineController::class, 'release'])->name('stock-quarantine.release');
    Route::post('stock-adjustments/{stockAdjustment}/reject', [StockAdjustmentController::class, 'reject'])->name('stock-adjustments.reject');

    // Expiring stock and "Write off expired" (stage 11, step 5): the write-off files an adjustment.
    Route::get('stock/expiring', [StockExpiryController::class, 'index'])->name('stock.expiring');
    Route::post('stock/expiring/write-off', [StockExpiryController::class, 'writeOff'])->name('stock.expiring.write-off');

    // Low stock (stage 11c, step 1): the one report, from LowStockQuery; selected rows become a draft purchase order.
    Route::get('stock/low-stock', [StockLowStockController::class, 'index'])->name('stock.low-stock');
    Route::post('stock/low-stock/purchase-order', [StockLowStockController::class, 'createPurchaseOrder'])->name('stock.low-stock.purchase-order');
});

require __DIR__.'/auth.php';

// The platform console (Phase 5): platform operators only, outside every
// business, and not while impersonating; everyone else gets a 404.
Route::middleware(['auth', 'platform', ProtectAgainstSpam::class])->prefix('platform')->name('platform.')->group(function () {
    Route::get('/', PlatformDashboardController::class)->name('dashboard');

    Route::get('businesses', [PlatformBusinessController::class, 'index'])->name('businesses.index');
    Route::get('businesses/{business}', [PlatformBusinessController::class, 'show'])->name('businesses.show');
    Route::post('businesses/{business}/suspend', [PlatformBusinessController::class, 'suspend'])->name('businesses.suspend');
    Route::post('businesses/{business}/reactivate', [PlatformBusinessController::class, 'reactivate'])->name('businesses.reactivate');
    Route::put('businesses/{business}/plan', [PlatformBusinessController::class, 'changePlan'])->name('businesses.plan');
    Route::post('businesses/{business}/trial', [PlatformBusinessController::class, 'extendTrial'])->name('businesses.trial');
    Route::post('businesses/{business}/payments', [PlatformPaymentController::class, 'store'])->name('businesses.payments.store');
    Route::post('businesses/{business}/members/{member}/impersonate', [PlatformImpersonationController::class, 'start'])->name('businesses.impersonate');
    Route::post('businesses/{business}/roles/{copy}/reset', [PlatformRoleTemplateController::class, 'resetCopy'])->name('businesses.roles.reset');

    Route::get('roles', [PlatformRoleTemplateController::class, 'index'])->name('roles.index');
    Route::get('roles/{role}/edit', [PlatformRoleTemplateController::class, 'edit'])->name('roles.edit');
    Route::put('roles/{role}', [PlatformRoleTemplateController::class, 'update'])->name('roles.update');
    Route::post('roles/{role}/apply', [PlatformRoleTemplateController::class, 'applyToCopies'])->name('roles.apply');
});

// Ending an impersonation (Phase 5): by then the signed-in user is the
// impersonated one, so this sits outside the console group.
Route::post('impersonation/end', [PlatformImpersonationController::class, 'end'])->middleware(['auth', ProtectAgainstSpam::class])->name('impersonation.end');
