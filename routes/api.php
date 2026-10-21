<?php

use App\Http\Controllers\Admin\AdminUserController;
use App\Http\Controllers\Admin\BonusController;
use App\Http\Controllers\Admin\CategoryController;
use App\Http\Controllers\Admin\GeographyController;
use App\Http\Controllers\Admin\ImpersonationController;
use App\Http\Controllers\Admin\OfficeMaintenanceSettingsController;
use App\Http\Controllers\Admin\OrderController as AdminOrderController;
use App\Http\Controllers\Admin\PackageController;
use App\Http\Controllers\Admin\PaymentSettingsController;
use App\Http\Controllers\Admin\ProductController;
use App\Http\Controllers\Api\CabinetController;
use App\Http\Controllers\Api\CatalogController;
use App\Http\Controllers\Api\MaintenanceController;
use App\Http\Controllers\Api\PaymeMerchantController;
use App\Http\Controllers\Api\TelegramWebhookController;
use App\Http\Controllers\Api\WebsiteController;
use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\PasswordResetController;
use App\Http\Controllers\Auth\RegistrationController;
use App\Http\Controllers\Auth\SponsorController;
use App\Http\Controllers\Office\NotificationController;
use App\Http\Controllers\Office\PaymeTopUpController;
use App\Http\Controllers\Office\PersonalPartnersController;
use App\Http\Controllers\Office\SettingsController;
use App\Http\Controllers\Office\TransferController;
use App\Http\Controllers\Office\TreeController;
use App\Http\Controllers\StorefrontController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Integrations
|--------------------------------------------------------------------------
| Third-party protocols with their own authentication.
*/

Route::post('/payme/merchant', PaymeMerchantController::class)->name('api.payme.merchant');
Route::post('/telegram/webhook', TelegramWebhookController::class)->name('api.telegram.webhook');

/*
|--------------------------------------------------------------------------
| Application API v1
|--------------------------------------------------------------------------
| Shared by the Flutter app (bearer tokens it stores itself) and the Next.js
| frontend (bearer tokens its server keeps in HttpOnly cookies). Workflow state
| travels in the X-Flow-Token header; Laravel sets no cookies.
*/

Route::prefix('v1')->middleware(['flow', 'api.context'])->group(function (): void {
    Route::post('/auth/refresh', [AuthController::class, 'refresh'])->middleware('throttle:30,1')->name('auth.refresh');
    Route::post('/auth/logout', [AuthController::class, 'logout'])->middleware('throttle:30,1')->name('auth.logout');
    Route::get('/session', [AuthController::class, 'session'])->name('auth.session');
    Route::post('/locale', [AuthController::class, 'locale'])->name('locale.update');
    Route::get('/maintenance', [MaintenanceController::class, 'show'])->name('maintenance.show');

    Route::middleware('guest')->group(function (): void {
        Route::post('/login', [LoginController::class, 'store'])->middleware('throttle:auth-flows')->name('auth.login');
        Route::get('/login/branch', [LoginController::class, 'branch'])->name('auth.branch');
        Route::post('/login/branch', [LoginController::class, 'selectBranch'])->middleware('throttle:auth-flows')->name('auth.branch.select');

        Route::get('/register', [RegistrationController::class, 'show'])->name('auth.register.show');
        Route::get('/register/sponsors', [SponsorController::class, 'index'])->name('auth.register.sponsors');
        Route::post('/register', [RegistrationController::class, 'store'])->middleware('throttle:auth-flows')->name('auth.register');
        Route::post('/register/verify', [RegistrationController::class, 'verify'])->middleware('throttle:auth-flows')->name('auth.register.verify');
        Route::post('/register/resend', [RegistrationController::class, 'resend'])->middleware('throttle:auth-flows')->name('auth.register.resend');
        Route::post('/register/edit', [RegistrationController::class, 'edit'])->name('auth.register.edit');

        Route::get('/forgot-password', [PasswordResetController::class, 'show'])->name('auth.password.show');
        Route::post('/forgot-password', [PasswordResetController::class, 'store'])->middleware('throttle:auth-flows')->name('auth.password.request');
        Route::post('/forgot-password/branch', [PasswordResetController::class, 'selectBranch'])->middleware('throttle:auth-flows')->name('auth.password.branch');
        Route::post('/forgot-password/verify', [PasswordResetController::class, 'verify'])->middleware('throttle:auth-flows')->name('auth.password.verify');
        Route::post('/forgot-password/resend', [PasswordResetController::class, 'resend'])->middleware('throttle:auth-flows')->name('auth.password.resend');
        Route::delete('/forgot-password', [PasswordResetController::class, 'destroy'])->name('auth.password.cancel');
        Route::post('/reset-password', [PasswordResetController::class, 'update'])->middleware('throttle:auth-flows')->name('auth.password.reset');
    });

    Route::prefix('website')->name('website.')->group(function (): void {
        Route::get('/products', [WebsiteController::class, 'products'])->name('products');
        Route::get('/programs', [WebsiteController::class, 'programs'])->name('programs');
        Route::get('/sitemap', [WebsiteController::class, 'sitemap'])->name('sitemap');
    });

    Route::prefix('catalog')->name('catalog.')->group(function (): void {
        Route::get('/', [CatalogController::class, 'index'])->name('index');
        Route::get('/products', [CatalogController::class, 'products'])->name('products');
        Route::get('/products/{slug}', [CatalogController::class, 'product'])->name('product');
        Route::get('/programs/{program}', [CatalogController::class, 'program'])->whereIn('program', ['pro', 'elite'])->name('program');
        Route::get('/programs/{program}/variants/{variant}', [CatalogController::class, 'variant'])->whereIn('program', ['pro', 'elite'])->whereNumber('variant')->name('variant');
        Route::get('/packages/{package:slug}', [CatalogController::class, 'package'])->name('package');
    });

    Route::post('/{locale}/shopping/intent', [StorefrontController::class, 'intent'])->whereIn('locale', ['ru', 'uz', 'kk'])->name('store.intent');

    Route::middleware('auth')->post('/impersonation/leave', [ImpersonationController::class, 'destroy'])->name('impersonation.leave');

    Route::middleware(['auth', 'office-available'])->group(function (): void {
        Route::get('/auth/me', [AuthController::class, 'me'])->name('auth.me');
        Route::get('/profile', [AuthController::class, 'me'])->name('profile.show');
        Route::patch('/profile/password', [SettingsController::class, 'updatePassword'])->middleware('throttle:5,1')->name('profile.password');

        Route::get('/dashboard', [CabinetController::class, 'dashboard'])->name('office.dashboard');
        Route::get('/balance', [CabinetController::class, 'balance'])->name('office.balance');
        Route::get('/transactions', [CabinetController::class, 'transactions'])->name('office.transactions');
        Route::get('/balance/recipients', [TransferController::class, 'recipients'])->middleware('throttle:60,1')->name('office.recipients');
        Route::post('/balance/transfers', [TransferController::class, 'store'])->middleware('throttle:10,1')->name('office.transfers.store');
        Route::get('/balance/top-ups/quote', [PaymeTopUpController::class, 'quote'])->middleware('throttle:60,1')->name('office.top-ups.quote');
        Route::post('/balance/top-ups', [PaymeTopUpController::class, 'store'])->middleware('throttle:10,1')->name('office.top-ups.store');
        Route::get('/status', [CabinetController::class, 'status'])->name('office.status');
        Route::get('/orders', [CabinetController::class, 'orders'])->name('office.orders.index');
        Route::get('/orders/{order}', [CabinetController::class, 'order'])->name('office.orders.show');
        Route::get('/partners', [PersonalPartnersController::class, 'index'])->name('office.partners');
        Route::get('/tree', [CabinetController::class, 'tree'])->name('office.tree');
        Route::get('/tree/subtree', [TreeController::class, 'subtree'])->name('office.tree.subtree');
        Route::get('/tree/search', [TreeController::class, 'search'])->name('office.tree.search');
        Route::get('/tree/available', [TreeController::class, 'available'])->name('office.tree.available');
        Route::post('/tree/placements', [TreeController::class, 'place'])->name('office.tree.place');
        Route::get('/notifications', [NotificationController::class, 'index'])->name('office.notifications.index');
        Route::get('/notifications/unread-count', [NotificationController::class, 'unreadCount'])->name('office.notifications.unread-count');
        Route::post('/notifications/read-all', [NotificationController::class, 'markAllAsRead'])->name('office.notifications.read-all');
        Route::patch('/notifications/{notification}/read', [NotificationController::class, 'markAsRead'])->name('office.notifications.read');

        Route::prefix('{locale}')->whereIn('locale', ['ru', 'uz', 'kk'])->name('store.')->group(function (): void {
            Route::get('/cart', [StorefrontController::class, 'cart'])->name('cart');
            Route::post('/cart', [StorefrontController::class, 'add'])->name('cart.add');
            Route::patch('/cart/{item}', [StorefrontController::class, 'updateCart'])->name('cart.update');
            Route::get('/favorites', [StorefrontController::class, 'favorites'])->name('favorites');
            Route::post('/favorites', [StorefrontController::class, 'favorite'])->name('favorites.store');
            Route::get('/checkout', [StorefrontController::class, 'checkout'])->name('checkout');
            Route::post('/checkout', [StorefrontController::class, 'store'])->middleware('throttle:10,1')->name('checkout.store');
            Route::get('/checkout/regions/{region}/districts', [StorefrontController::class, 'districts'])->name('checkout.districts');
            Route::get('/orders/{order}/confirmation', [StorefrontController::class, 'confirmation'])->name('confirmation');
            Route::get('/packages/{package:slug}/upgrade', [StorefrontController::class, 'upgrades'])->name('upgrades');
        });
    });

    Route::middleware(['auth', 'admin'])->prefix('admin')->name('admin.')->group(function (): void {
        Route::get('/users', [AdminUserController::class, 'index'])->name('users.index');
        Route::patch('/users/{user:public_id}', [AdminUserController::class, 'update'])->name('users.update');
        Route::post('/users/{user:public_id}/ban', [AdminUserController::class, 'ban'])->name('users.ban');
        Route::delete('/users/{user:public_id}/ban', [AdminUserController::class, 'unban'])->name('users.unban');
        Route::post('/users/{user:public_id}/impersonate', [ImpersonationController::class, 'store'])->name('users.impersonate');

        Route::apiResource('products', ProductController::class)->whereNumber('product');
        Route::apiResource('categories', CategoryController::class)->parameters(['categories' => 'category'])->whereNumber('category');

        Route::get('/packages/products', [PackageController::class, 'products'])->name('packages.products');
        Route::get('/packages', [PackageController::class, 'index'])->name('packages.index');
        Route::get('/packages/{package}', [PackageController::class, 'show'])->whereNumber('package')->name('packages.show');
        Route::match(['put', 'patch'], '/packages/{package}', [PackageController::class, 'update'])->whereNumber('package')->name('packages.update');
        Route::post('/package-upgrade-rules', [PackageController::class, 'storeRule'])->name('package-rules.store');
        Route::patch('/package-upgrade-rules/{rule}', [PackageController::class, 'updateRule'])->name('package-rules.update');

        Route::get('/geography', [GeographyController::class, 'index'])->name('geography');
        Route::post('/regions', [GeographyController::class, 'storeRegion'])->name('regions.store');
        Route::patch('/regions/{region}', [GeographyController::class, 'updateRegion'])->name('regions.update');
        Route::delete('/regions/{region}', [GeographyController::class, 'deleteRegion'])->name('regions.destroy');
        Route::post('/districts', [GeographyController::class, 'storeDistrict'])->name('districts.store');
        Route::patch('/districts/{district}', [GeographyController::class, 'updateDistrict'])->name('districts.update');
        Route::delete('/districts/{district}', [GeographyController::class, 'deleteDistrict'])->name('districts.destroy');

        Route::get('/orders', [AdminOrderController::class, 'index'])->name('orders.index');
        Route::get('/orders/{order}', [AdminOrderController::class, 'show'])->name('orders.show');
        Route::patch('/orders/{order}', [AdminOrderController::class, 'update'])->name('orders.update');

        Route::get('/bonuses', [BonusController::class, 'index'])->name('bonuses.index');
        Route::patch('/bonus-settings', [BonusController::class, 'update'])->name('bonuses.settings');

        Route::get('/settings/payments', [PaymentSettingsController::class, 'index'])->name('settings.payments');
        Route::patch('/settings/payments', [PaymentSettingsController::class, 'update'])->name('settings.payments.update');
        Route::get('/settings/maintenance', [OfficeMaintenanceSettingsController::class, 'index'])->name('settings.maintenance');
        Route::patch('/settings/maintenance', [OfficeMaintenanceSettingsController::class, 'update'])->name('settings.maintenance.update');
    });
});
