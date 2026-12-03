<?php

use App\Http\Controllers\AddressController;
use App\Http\Controllers\Admin\TenantController as AdminTenantController;
use App\Http\Controllers\AnalyticsController;
use App\Http\Controllers\Auth\EmailVerificationController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\RegisterController;
use App\Http\Controllers\FeedbackController;
use App\Http\Controllers\SupportController;
use App\Http\Controllers\BelpostController;
use App\Http\Controllers\CourierController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\ConnectionController;
use App\Http\Controllers\EvropostController;
use App\Http\Controllers\EvropostStoreController;
use App\Http\Controllers\FinanceController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\TransportDocController;
use App\Http\Controllers\SrPushController;
use App\Http\Controllers\OnboardingController;
use App\Http\Controllers\OrderFeedController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\SubscriptionBannerController;
use App\Http\Controllers\TenantSettingController;
use App\Http\Controllers\UserController;
use Illuminate\Support\Facades\Route;

// Auth
Route::get('/login', [LoginController::class, 'showLoginForm'])->name('login')->middleware('guest');
Route::post('/login', [LoginController::class, 'login'])->name('login.post')->middleware('guest');
Route::get('/register', [RegisterController::class, 'showRegistrationForm'])->name('register')->middleware('guest');
Route::post('/register', [RegisterController::class, 'register'])->name('register.post')->middleware(['guest', 'throttle:6,1']);
Route::post('/logout', [LoginController::class, 'logout'])->name('logout');

Route::middleware('auth')->group(function () {
    Route::get('/email/verify', [EmailVerificationController::class, 'show'])->name('email.verify.show');
    Route::post('/email/verify', [EmailVerificationController::class, 'verify'])
        ->name('email.verify')
        ->middleware('throttle:10,1');
    Route::post('/email/verify/resend', [EmailVerificationController::class, 'resend'])
        ->name('email.verify.resend')
        ->middleware('throttle:6,1');
});

Route::middleware(['auth', 'tenant'])->group(function () {
    Route::get('/support', [SupportController::class, 'index'])->name('support.index');
    Route::post('/support', [SupportController::class, 'store'])
        ->name('support.store')
        ->middleware('throttle:support');

    Route::post('/feedback/later', [FeedbackController::class, 'later'])
        ->name('feedback.later');
    Route::post('/feedback', [FeedbackController::class, 'store'])
        ->name('feedback.store')
        ->middleware('throttle:feedback');
});

// Root redirect
Route::get('/', fn () => redirect('/orders'));

// Orders (protected, tenant-scoped via middleware in controller)
// ТН-2 / ТТН-1 на бланках строгой отчётности (store: admin + manager)
Route::prefix('transport-docs')->name('transportDocs.')->middleware('tenant.type:store')->group(function () {
    Route::post('/check', [TransportDocController::class, 'check'])->name('check');
    Route::get('/print.pdf', [TransportDocController::class, 'pdf'])->name('print');
    Route::get('/sample.pdf', [TransportDocController::class, 'sample'])->name('sample');
    Route::get('/orders/{orderId}/history', [TransportDocController::class, 'history'])->whereNumber('orderId')->name('history');
});

Route::prefix('orders')->name('orders.')->group(function () {
    Route::get('/', [OrderController::class, 'index'])->name('index');
    Route::get('/import', [OrderController::class, 'importPage'])->name('import');
    Route::post('/import-csv', [OrderController::class, 'importCsv'])->name('importCsv');
    Route::get('/create', [OrderController::class, 'create'])->name('create');
    Route::post('/', [OrderController::class, 'store'])->name('store');
    Route::post('/refresh-tracking', [OrderController::class, 'refreshTracking'])->name('refreshTracking');
    Route::post('/cancel-tracking', [OrderController::class, 'cancelTracking'])->name('cancelTracking');
    Route::patch('/bulk-status', [OrderController::class, 'bulkUpdateStatus'])->name('bulkUpdateStatus');
    Route::get('/{order}', [OrderController::class, 'show'])->name('show');
    Route::put('/{order}', [OrderController::class, 'update'])->name('update');
    Route::patch('/{order}/status', [OrderController::class, 'updateStatus'])->name('updateStatus');
    Route::post('/{order}/customer-prefill/ack', [CustomerController::class, 'acknowledgePrefill'])->name('customerPrefill.ack');
    Route::patch('/{order}/delivery-type', [OrderController::class, 'updateDeliveryType'])->name('updateDeliveryType');
    Route::delete('/{order}', [OrderController::class, 'destroy'])->name('destroy');
});

// Belpost (protected, tenant-scoped via middleware in controller)
Route::prefix('belpost')->name('belpost.')->middleware('tenant.type:store')->group(function () {
    Route::get('/', [BelpostController::class, 'index'])->name('index');
    Route::post('/batches', [BelpostController::class, 'createBatch'])->name('batches.create');
    Route::post('/batches/delete', [BelpostController::class, 'destroyBatches'])->name('batches.destroy');
    Route::post('/batches/{batch}/items', [BelpostController::class, 'processOrder'])->name('batches.processOrder');
    Route::post('/batches/{batch}/items/{order}/remove', [BelpostController::class, 'removeOrder'])->name('batches.removeOrder');
    Route::post('/batches/{batch}/commit', [BelpostController::class, 'commit'])->name('batches.commit');
    Route::post('/batches/{batch}/download-blanks', [BelpostController::class, 'downloadBlanks'])->name('batches.downloadBlanks');
    Route::post('/batches/{batch}/download-partial-receipt-opis', [BelpostController::class, 'downloadPartialReceiptOpis'])->name('batches.downloadPartialReceiptOpis');
    Route::get('/batches/{batch}/labels.pdf', [BelpostController::class, 'downloadBlanks'])->name('batches.labelsPdf');
});

// Europochta (Phase 4)
Route::prefix('europochta')->name('europochta.')->middleware('tenant.type:store')->group(function () {
    Route::get('/', [EvropostController::class, 'index'])->name('index');
    Route::post('/orders/{order}/register', [EvropostController::class, 'register'])->name('register');
    Route::post('/register-all', [EvropostController::class, 'registerAll'])->name('registerAll');
    Route::post('/labels', [EvropostController::class, 'labels'])->name('labels');
});

// Customer base (store only)
Route::prefix('customers')->name('customers.')->middleware('tenant.type:store')->group(function () {
    Route::get('/', [CustomerController::class, 'index'])->name('index');
    Route::get('/{customer}', [CustomerController::class, 'show'])->name('show');
});

// Courier queue
Route::prefix('courier')->name('courier.')->middleware('tenant.type:store')->group(function () {
    Route::get('/', [CourierController::class, 'index'])->name('index');
    Route::get('/orders/{order}/sheet.pdf', [CourierController::class, 'sheet'])->name('sheet');
    Route::post('/orders/{order}/telegram', [CourierController::class, 'telegram'])->name('telegram');
    Route::post('/telegram-all', [CourierController::class, 'telegramAll'])->name('telegramAll');
});

require __DIR__ . '/packing.php';

// Products (store only)
Route::prefix('products')->name('products.')->middleware('tenant.type:store')->group(function () {
    Route::get('/', [ProductController::class, 'index'])->name('index');
    Route::post('/', [ProductController::class, 'store'])->name('store');
    Route::put('/{product}', [ProductController::class, 'update'])->name('update');
    Route::delete('/{product}', [ProductController::class, 'destroy'])->name('destroy');
    Route::post('/{product}/variations', [ProductController::class, 'storeVariation'])->name('variations.store');
    Route::put('/{product}/variations/{variation}', [ProductController::class, 'updateVariation'])->name('variations.update');
    Route::delete('/{product}/variations/{variation}', [ProductController::class, 'destroyVariation'])->name('variations.destroy');
});

// Call-center analytics
Route::get('/analytics', [AnalyticsController::class, 'index'])->name('analytics.index');

// Finance (Phase 5)
Route::prefix('finances')->name('finances.')->middleware('tenant.type:store')->group(function () {
    Route::get('/', [FinanceController::class, 'index'])->name('index');
    Route::post('/expenses', [FinanceController::class, 'storeExpense'])->name('expenses.store');
    Route::put('/expenses/{expense}', [FinanceController::class, 'updateExpense'])->name('expenses.update');
    Route::delete('/expenses/{expense}', [FinanceController::class, 'destroyExpense'])->name('expenses.destroy');
    Route::post('/income', [FinanceController::class, 'storeIncome'])->name('income.store');
    Route::put('/income/{income}', [FinanceController::class, 'updateIncome'])->name('income.update');
    Route::delete('/income/{income}', [FinanceController::class, 'destroyIncome'])->name('income.destroy');
});

// Shop funnel reports (store admin/manager; type + gate in controller, like analytics)
Route::get('/reports', [ReportController::class, 'index'])->name('reports.index');

// Onboarding (store checklist; dismiss/restore allowed in read-only)
Route::prefix('onboarding')->name('onboarding.')->middleware(['auth', 'tenant'])->group(function () {
    Route::post('/dismiss', [OnboardingController::class, 'dismiss'])->name('dismiss');
    Route::post('/restore', [OnboardingController::class, 'restore'])->name('restore');
    Route::post('/skip-optional', [OnboardingController::class, 'skipOptional'])->name('skipOptional');
    Route::post('/welcome-seen', [OnboardingController::class, 'welcomeSeen'])->name('welcomeSeen');
});

Route::post('/subscription/dismiss-banner', [SubscriptionBannerController::class, 'dismiss'])
    ->name('subscription.dismissBanner');

// Settings (Phase 5)
Route::prefix('settings')->name('settings.')->group(function () {
    Route::get('/', [TenantSettingController::class, 'index'])->name('index');
    Route::patch('/theme', [TenantSettingController::class, 'updateTheme'])->name('theme');
    Route::post('/', [TenantSettingController::class, 'update'])->name('update');
    Route::post('/order-columns', [TenantSettingController::class, 'updateOrderColumns'])->name('orderColumns');
    Route::post('/transport-docs', [TransportDocController::class, 'saveSettings'])->middleware('tenant.type:store')->name('transportDocs');
    Route::post('/generate-webhook-secret', [TenantSettingController::class, 'generateWebhookSecret'])->name('generateWebhookSecret');
    Route::post('/europochta/refresh-stores', [TenantSettingController::class, 'refreshEuropochtaStores'])->name('europochta.refreshStores');
    Route::post('/telegram/test', [TenantSettingController::class, 'testTelegram'])->name('telegram.test');
    Route::post('/salesrender/check', [TenantSettingController::class, 'checkSalesrender'])->name('salesrender.check');
    Route::post('/salesrender/retry-blocked', [TenantSettingController::class, 'retrySalesrenderBlocked'])->name('salesrender.retryBlocked');
    Route::post('/digest/send-now', [TenantSettingController::class, 'sendDigestNow'])->name('digest.sendNow');
    Route::post('/reveal-webhook-secret', [TenantSettingController::class, 'revealWebhookSecret'])->name('revealWebhookSecret');
    Route::post('/schedule-deletion', [TenantSettingController::class, 'scheduleDeletion'])->name('scheduleDeletion')->withoutMiddleware('tenant.writable');
    Route::post('/cancel-deletion', [TenantSettingController::class, 'cancelDeletion'])->name('cancelDeletion')->withoutMiddleware('tenant.writable');
    Route::post('/regenerate-connection-code', [ConnectionController::class, 'regenerateConnectionCode'])->name('regenerateConnectionCode');
});

// Tenant connections
Route::prefix('connections')->name('connections.')->middleware(['auth', 'tenant'])->group(function () {
    Route::get('/', [ConnectionController::class, 'index'])->name('index');
    Route::post('/', [ConnectionController::class, 'store'])->name('store')->middleware('throttle:connections');
    Route::post('/{connection}/approve', [ConnectionController::class, 'approve'])->name('approve');
    Route::post('/{connection}/reject', [ConnectionController::class, 'reject'])->name('reject');
    Route::post('/{connection}/disconnect', [ConnectionController::class, 'disconnect'])->name('disconnect');
});

// User management (Phase 5 — admin only)
Route::prefix('users')->name('users.')->group(function () {
    Route::get('/', [UserController::class, 'index'])->name('index');
    Route::post('/', [UserController::class, 'store'])->name('store');
    Route::put('/{user}', [UserController::class, 'update'])->name('update');
    Route::delete('/{user}', [UserController::class, 'destroy'])->name('destroy');
});

// Authenticated AJAX endpoints (session-based auth, inside web middleware group)
Route::prefix('api')->name('api.')->middleware(['auth', 'tenant', 'tenant.writable'])->group(function () {
    Route::get('/address/search', [AddressController::class, 'search'])->name('address.search')->withoutMiddleware('tenant.writable');
    Route::get('/customers/lookup', [CustomerController::class, 'lookup'])->name('customers.lookup')->withoutMiddleware('tenant.writable');
    Route::get('/europochta/stores/search', [EvropostStoreController::class, 'search'])->name('europochta.stores.search')->withoutMiddleware('tenant.writable');
    Route::get('/orders/tracking-status', [OrderController::class, 'trackingStatus'])->name('orders.trackingStatus')->withoutMiddleware('tenant.writable');
    Route::get('/orders/feed', [OrderFeedController::class, 'index'])->name('orders.feed')->withoutMiddleware('tenant.writable');
    Route::post('/tracking/auto-notice/dismiss', [OrderController::class, 'dismissTrackingNotice'])->name('tracking.dismissNotice');
    Route::post('/sr-sync/failures/dismiss', [OrderController::class, 'dismissSrSyncFailures'])->name('srSync.dismissFailures');
    Route::post('/orders/{order}/sr-push/retry', [SrPushController::class, 'retry'])->name('orders.srPush.retry');
    Route::post('/orders/{order}/sr-push/resolve', [SrPushController::class, 'resolve'])->name('orders.srPush.resolve');
});

// Super-admin panel
Route::prefix('admin')->name('admin.')->middleware('auth')->group(function () {
    Route::get('/tenants', [AdminTenantController::class, 'index'])->name('tenants.index');
    Route::patch('/tenants/{tenant}', [AdminTenantController::class, 'update'])->name('tenants.update');
    Route::post('/tenants/{tenant}/activate', [AdminTenantController::class, 'activate'])->name('tenants.activate');
    Route::post('/tenants/{tenant}/extend-subscription', [AdminTenantController::class, 'extendSubscription'])->name('tenants.extendSubscription');
    Route::post('/tenants/{tenant}/extend-trial', [AdminTenantController::class, 'extendTrial'])->name('tenants.extendTrial');
    Route::post('/tenants/{tenant}/leads-enabled', [AdminTenantController::class, 'setLeadsEnabled'])->name('tenants.leadsEnabled');
    Route::post('/tenants/{tenant}/archive', [AdminTenantController::class, 'archive'])->name('tenants.archive');
    Route::post('/tenants/{tenant}/unarchive', [AdminTenantController::class, 'unarchive'])->name('tenants.unarchive');
    Route::post('/tenants/{tenant}/cancel-deletion', [AdminTenantController::class, 'cancelDeletion'])->name('tenants.cancelDeletion');
    Route::delete('/tenants/{tenant}', [AdminTenantController::class, 'destroy'])->name('tenants.destroy');
});
