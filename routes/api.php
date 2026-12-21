<?php

use App\Http\Controllers\Admin\AdminUserController;
use App\Http\Controllers\Admin\BalanceController as AdminBalanceController;
use App\Http\Controllers\Admin\BonusController;
use App\Http\Controllers\Admin\CategoryController;
use App\Http\Controllers\Admin\DashboardController as AdminDashboardController;
use App\Http\Controllers\Admin\GeographyController;
use App\Http\Controllers\Admin\GiftController;
use App\Http\Controllers\Admin\ImpersonationController;
use App\Http\Controllers\Admin\Miti\BroadcastController as MitiBroadcastController;
use App\Http\Controllers\Admin\Miti\EventController as MitiEventController;
use App\Http\Controllers\Admin\Miti\FirstStepController as MitiFirstStepController;
use App\Http\Controllers\Admin\Miti\MaterialCategoryController as MitiMaterialCategoryController;
use App\Http\Controllers\Admin\Miti\MaterialController as MitiMaterialController;
use App\Http\Controllers\Admin\Miti\NewsController as MitiNewsController;
use App\Http\Controllers\Admin\Miti\UserAccessController as MitiUserAccessController;
use App\Http\Controllers\Admin\Miti\VideoCategoryController as MitiVideoCategoryController;
use App\Http\Controllers\Admin\Miti\VideoController as MitiVideoController;
use App\Http\Controllers\Admin\OfficeMaintenanceSettingsController;
use App\Http\Controllers\Admin\OrderController as AdminOrderController;
use App\Http\Controllers\Admin\PackageController;
use App\Http\Controllers\Admin\PaymentSettingsController;
use App\Http\Controllers\Admin\ProductController;
use App\Http\Controllers\Admin\ReportController;
use App\Http\Controllers\Api\BunnyStreamWebhookController;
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
use App\Http\Controllers\Auth\TelegramLoginController;
use App\Http\Controllers\Auth\TelegramMiniAppController;
use App\Http\Controllers\Office\MitiController;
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
Route::post('/bunny/stream-webhook', BunnyStreamWebhookController::class)->middleware('throttle:120,1')->name('api.bunny.webhook');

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
    // Telegram Mini App sign-in with verified initData (also when a stale session exists).
    Route::post('/auth/telegram', [TelegramMiniAppController::class, 'authenticate'])->middleware('throttle:30,1')->name('auth.telegram');

    Route::middleware('guest')->group(function (): void {
        // Telegram Login: the only way to sign in. Accounts are matched by the phone Telegram verified.
        Route::post('/auth/telegram-login', [TelegramLoginController::class, 'start'])->middleware('throttle:auth-flows')->name('auth.telegram-login');
        Route::post('/auth/telegram-login/callback', [TelegramLoginController::class, 'callback'])->middleware('throttle:auth-flows')->name('auth.telegram-login.callback');
        Route::get('/auth/telegram-login/registration', [TelegramLoginController::class, 'registration'])->name('auth.telegram-login.registration');
        Route::post('/auth/telegram-login/registration', [TelegramLoginController::class, 'register'])->middleware('throttle:auth-flows')->name('auth.telegram-login.register');

        // Several accounts on one phone (UZ and KZ): choose the market after signing in.
        Route::get('/login/branch', [LoginController::class, 'branch'])->name('auth.branch');
        Route::post('/login/branch', [LoginController::class, 'selectBranch'])->middleware('throttle:auth-flows')->name('auth.branch.select');
        Route::get('/register/sponsors', [SponsorController::class, 'index'])->name('auth.register.sponsors');

        // Switched off (auth.password_sign_in); kept for a future phone + code registration.
        Route::middleware('password-sign-in')->group(function (): void {
            Route::post('/login', [LoginController::class, 'store'])->middleware('throttle:auth-flows')->name('auth.login');

            Route::get('/register', [RegistrationController::class, 'show'])->name('auth.register.show');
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
        Route::patch('/profile/password', [SettingsController::class, 'updatePassword'])->middleware(['password-sign-in', 'throttle:5,1'])->name('profile.password');

        Route::get('/dashboard', [CabinetController::class, 'dashboard'])->name('office.dashboard');
        Route::get('/balance', [CabinetController::class, 'balance'])->name('office.balance');
        Route::get('/transactions', [CabinetController::class, 'transactions'])->name('office.transactions');
        Route::get('/balance/recipients', [TransferController::class, 'recipients'])->middleware('throttle:60,1')->name('office.recipients');
        Route::post('/balance/transfers', [TransferController::class, 'store'])->middleware(['funds-unlocked', 'throttle:10,1'])->name('office.transfers.store');
        Route::get('/balance/top-ups/quote', [PaymeTopUpController::class, 'quote'])->middleware('throttle:60,1')->name('office.top-ups.quote');
        Route::post('/balance/top-ups', [PaymeTopUpController::class, 'store'])->middleware(['funds-unlocked', 'throttle:10,1'])->name('office.top-ups.store');
        Route::get('/status', [CabinetController::class, 'status'])->name('office.status');
        Route::get('/orders', [CabinetController::class, 'orders'])->name('office.orders.index');
        Route::get('/orders/{order}', [CabinetController::class, 'order'])->name('office.orders.show');
        Route::get('/partners', [PersonalPartnersController::class, 'index'])->name('office.partners');
        Route::get('/tree', [CabinetController::class, 'tree'])->name('office.tree');
        Route::get('/tree/subtree', [TreeController::class, 'subtree'])->name('office.tree.subtree');
        Route::get('/tree/linear', [TreeController::class, 'linear'])->name('office.tree.linear');
        Route::get('/tree/search', [TreeController::class, 'search'])->name('office.tree.search');
        Route::get('/tree/available', [TreeController::class, 'available'])->name('office.tree.available');
        Route::post('/tree/placements', [TreeController::class, 'place'])->name('office.tree.place');
        Route::get('/notifications', [NotificationController::class, 'index'])->name('office.notifications.index');
        Route::get('/notifications/unread-count', [NotificationController::class, 'unreadCount'])->name('office.notifications.unread-count');
        Route::post('/notifications/read-all', [NotificationController::class, 'markAllAsRead'])->name('office.notifications.read-all');
        Route::patch('/notifications/{notification}/read', [NotificationController::class, 'markAsRead'])->name('office.notifications.read');
        Route::post('/telegram/link', [TelegramMiniAppController::class, 'link'])->middleware('throttle:10,1')->name('telegram.link');

        Route::prefix('miti')->name('miti.')->group(function (): void {
            Route::get('/overview', [MitiController::class, 'overview'])->name('overview');
            Route::get('/{section}/categories', [MitiController::class, 'categories'])->whereIn('section', ['learning', 'media'])->name('categories');
            Route::get('/{section}/categories/{category}', [MitiController::class, 'category'])->whereIn('section', ['learning', 'media'])->whereNumber('category')->name('category');
            Route::post('/videos/{video}/playback', [MitiController::class, 'playback'])->whereNumber('video')->middleware('throttle:60,1')->name('videos.playback');
            Route::put('/videos/{video}/progress', [MitiController::class, 'progress'])->whereNumber('video')->middleware('throttle:120,1')->name('videos.progress');
            Route::get('/first-steps', [MitiController::class, 'firstSteps'])->name('first-steps');
            Route::post('/first-steps/{step}/playback', [MitiController::class, 'firstStepPlayback'])->whereNumber('step')->middleware('throttle:60,1')->name('first-steps.playback');
            Route::get('/material-categories', [MitiController::class, 'materialCategories'])->name('material-categories');
            Route::get('/material-categories/{category}', [MitiController::class, 'materialCategory'])->whereNumber('category')->name('material-category');
            Route::get('/materials/{material}/download', [MitiController::class, 'download'])->whereNumber('material')->middleware('throttle:30,1')->name('materials.download');
            Route::get('/news', [MitiController::class, 'news'])->name('news');
            Route::get('/news/{news}', [MitiController::class, 'newsItem'])->whereNumber('news')->name('news.show');
            Route::get('/events', [MitiController::class, 'events'])->name('events');
        });

        Route::prefix('{locale}')->whereIn('locale', ['ru', 'uz', 'kk'])->name('store.')->group(function (): void {
            Route::get('/cart', [StorefrontController::class, 'cart'])->name('cart');
            Route::post('/cart', [StorefrontController::class, 'add'])->name('cart.add');
            Route::patch('/cart/{item}', [StorefrontController::class, 'updateCart'])->name('cart.update');
            Route::get('/favorites', [StorefrontController::class, 'favorites'])->name('favorites');
            Route::post('/favorites', [StorefrontController::class, 'favorite'])->name('favorites.store');
            Route::get('/checkout', [StorefrontController::class, 'checkout'])->name('checkout');
            Route::post('/checkout', [StorefrontController::class, 'store'])->middleware(['funds-unlocked', 'throttle:10,1'])->name('checkout.store');
            Route::get('/checkout/regions/{region}/districts', [StorefrontController::class, 'districts'])->name('checkout.districts');
            Route::get('/orders/{order}/confirmation', [StorefrontController::class, 'confirmation'])->name('confirmation');
            Route::get('/packages/{package:slug}/upgrade', [StorefrontController::class, 'upgrades'])->name('upgrades');
        });
    });

    Route::middleware(['auth', 'admin'])->prefix('admin')->name('admin.')->group(function (): void {
        Route::get('/dashboard', AdminDashboardController::class)->name('dashboard');
        Route::post('/balance/top-ups', [AdminBalanceController::class, 'store'])->middleware('throttle:5,10,admin-top-up|')->name('balance.top-ups.store');
        Route::post('/balance/top-ups/{topUp}/confirm', [AdminBalanceController::class, 'confirm'])->middleware('throttle:20,10,admin-top-up-confirm|')->name('balance.top-ups.confirm');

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

        Route::get('/bonuses', [BonusController::class, 'index'])->name('bonuses.index');

        Route::prefix('reports')->name('reports.')->group(function (): void {
            Route::get('/statistics', [ReportController::class, 'statistics'])->name('statistics');
            Route::get('/travelers', [ReportController::class, 'travelers'])->name('travelers');
            Route::patch('/travelers/{reward}', [ReportController::class, 'markTrip'])->whereNumber('reward')->name('travelers.update');
            Route::get('/packages', [ReportController::class, 'packages'])->name('packages');
            Route::get('/upgrades', [ReportController::class, 'upgrades'])->name('upgrades');
            Route::get('/bonuses/{type}', [ReportController::class, 'bonuses'])->whereIn('type', ['invite', 'cashback', 'step', 'pool'])->name('bonuses');
            Route::get('/pool-bonuses', [ReportController::class, 'poolBonuses'])->name('pool-bonuses');
        });
        Route::patch('/bonus-settings', [BonusController::class, 'update'])->name('bonuses.settings');

        Route::get('/settings/payments', [PaymentSettingsController::class, 'index'])->name('settings.payments');
        Route::patch('/settings/payments', [PaymentSettingsController::class, 'update'])->name('settings.payments.update');
        Route::get('/settings/maintenance', [OfficeMaintenanceSettingsController::class, 'index'])->name('settings.maintenance');
        Route::patch('/settings/maintenance', [OfficeMaintenanceSettingsController::class, 'update'])->name('settings.maintenance.update');
    });

    /*
     * Users: administrators and managers. Managers change partner accounts only and never roles.
     */
    Route::middleware(['auth', 'can:manage-users'])->prefix('admin/users')->name('admin.users.')->group(function (): void {
        Route::get('/', [AdminUserController::class, 'index'])->name('index');
        Route::middleware('can:manage-user,user')->group(function (): void {
            Route::patch('/{user:public_id}', [AdminUserController::class, 'update'])->name('update');
            Route::post('/{user:public_id}/ban', [AdminUserController::class, 'ban'])->name('ban');
            Route::delete('/{user:public_id}/ban', [AdminUserController::class, 'unban'])->name('unban');
            Route::post('/{user:public_id}/impersonate', [ImpersonationController::class, 'store'])->name('impersonate');
        });
    });

    /*
     * User statuses: administrators and managers (legacy rule).
     */
    Route::get('/admin/reports/ranks', [ReportController::class, 'ranks'])->middleware(['auth', 'can:view-rank-report'])->name('admin.reports.ranks');

    /*
     * Shop orders: administrators and storekeepers.
     */
    Route::middleware(['auth', 'can:manage-orders'])->prefix('admin/orders')->name('admin.orders.')->group(function (): void {
        Route::get('/', [AdminOrderController::class, 'index'])->name('index');
        Route::get('/{order}', [AdminOrderController::class, 'show'])->name('show');
        Route::patch('/{order}', [AdminOrderController::class, 'update'])->name('update');
    });

    /*
     * Partner gifts: administrators and managers (legacy rule).
     */
    Route::middleware(['auth', 'can:manage-gifts'])->prefix('admin/gift')->name('admin.gift.')->group(function (): void {
        Route::get('/users', [GiftController::class, 'index'])->name('users.index');
        Route::post('/users', [GiftController::class, 'update'])->name('users.update');
    });

    /*
     * MITI administration: administrators and managers (legacy rule).
     */
    Route::middleware(['auth', 'can:manage-miti'])->prefix('admin/miti')->name('admin.miti.')->group(function (): void {
        Route::prefix('{section}')->whereIn('section', ['learning', 'media'])->group(function (): void {
            Route::get('/categories', [MitiVideoCategoryController::class, 'index'])->name('categories.index');
            Route::post('/categories', [MitiVideoCategoryController::class, 'store'])->name('categories.store');
            Route::get('/categories/{category}', [MitiVideoCategoryController::class, 'show'])->whereNumber('category')->name('categories.show');
            Route::post('/categories/{category}', [MitiVideoCategoryController::class, 'update'])->whereNumber('category')->name('categories.update');
            Route::delete('/categories/{category}', [MitiVideoCategoryController::class, 'destroy'])->whereNumber('category')->name('categories.destroy');
            Route::post('/categories/{category}/translations', [MitiVideoCategoryController::class, 'link'])->whereNumber('category')->name('categories.link');
            Route::delete('/categories/{category}/translations', [MitiVideoCategoryController::class, 'unlink'])->whereNumber('category')->name('categories.unlink');

            Route::get('/videos', [MitiVideoController::class, 'index'])->name('videos.index');
            Route::post('/videos/upload-session', [MitiVideoController::class, 'uploadSession'])->middleware('throttle:30,1')->name('videos.upload-session');
            Route::get('/videos/{video}', [MitiVideoController::class, 'show'])->whereNumber('video')->name('videos.show');
            Route::post('/videos/{video}', [MitiVideoController::class, 'update'])->whereNumber('video')->name('videos.update');
            Route::delete('/videos/{video}', [MitiVideoController::class, 'destroy'])->whereNumber('video')->name('videos.destroy');
            Route::post('/videos/{video}/sync', [MitiVideoController::class, 'sync'])->whereNumber('video')->name('videos.sync');
            Route::post('/videos/{video}/translations', [MitiVideoController::class, 'link'])->whereNumber('video')->name('videos.link');
            Route::delete('/videos/{video}/translations', [MitiVideoController::class, 'unlink'])->whereNumber('video')->name('videos.unlink');
        });

        Route::get('/material-categories', [MitiMaterialCategoryController::class, 'index'])->name('material-categories.index');
        Route::post('/material-categories', [MitiMaterialCategoryController::class, 'store'])->name('material-categories.store');
        Route::get('/material-categories/{category}', [MitiMaterialCategoryController::class, 'show'])->whereNumber('category')->name('material-categories.show');
        Route::patch('/material-categories/{category}', [MitiMaterialCategoryController::class, 'update'])->whereNumber('category')->name('material-categories.update');
        Route::delete('/material-categories/{category}', [MitiMaterialCategoryController::class, 'destroy'])->whereNumber('category')->name('material-categories.destroy');
        Route::post('/material-categories/{category}/translations', [MitiMaterialCategoryController::class, 'link'])->whereNumber('category')->name('material-categories.link');
        Route::delete('/material-categories/{category}/translations', [MitiMaterialCategoryController::class, 'unlink'])->whereNumber('category')->name('material-categories.unlink');

        Route::get('/materials', [MitiMaterialController::class, 'index'])->name('materials.index');
        Route::post('/materials', [MitiMaterialController::class, 'store'])->name('materials.store');
        Route::post('/materials/{material}', [MitiMaterialController::class, 'update'])->whereNumber('material')->name('materials.update');
        Route::delete('/materials/{material}', [MitiMaterialController::class, 'destroy'])->whereNumber('material')->name('materials.destroy');
        Route::get('/materials/{material}/download', [MitiMaterialController::class, 'download'])->whereNumber('material')->name('materials.download');

        Route::get('/first-steps', [MitiFirstStepController::class, 'index'])->name('first-steps.index');
        Route::get('/first-steps/video-options', [MitiFirstStepController::class, 'videoOptions'])->name('first-steps.video-options');
        Route::post('/first-steps', [MitiFirstStepController::class, 'store'])->name('first-steps.store');
        Route::patch('/first-steps/{step}', [MitiFirstStepController::class, 'update'])->whereNumber('step')->name('first-steps.update');
        Route::delete('/first-steps/{step}', [MitiFirstStepController::class, 'destroy'])->whereNumber('step')->name('first-steps.destroy');

        Route::get('/news', [MitiNewsController::class, 'index'])->name('news.index');
        Route::post('/news', [MitiNewsController::class, 'store'])->name('news.store');
        Route::get('/news/{news}', [MitiNewsController::class, 'show'])->whereNumber('news')->name('news.show');
        Route::post('/news/{news}', [MitiNewsController::class, 'update'])->whereNumber('news')->name('news.update');
        Route::delete('/news/{news}', [MitiNewsController::class, 'destroy'])->whereNumber('news')->name('news.destroy');

        Route::get('/events', [MitiEventController::class, 'index'])->name('events.index');
        Route::post('/events', [MitiEventController::class, 'store'])->name('events.store');
        Route::get('/events/{event}', [MitiEventController::class, 'show'])->whereNumber('event')->name('events.show');
        Route::patch('/events/{event}', [MitiEventController::class, 'update'])->whereNumber('event')->name('events.update');
        Route::delete('/events/{event}', [MitiEventController::class, 'destroy'])->whereNumber('event')->name('events.destroy');

        Route::get('/users', [MitiUserAccessController::class, 'index'])->name('users.index');
        Route::patch('/users/{user}/rank-override', [MitiUserAccessController::class, 'updateRank'])->whereNumber('user')->name('users.rank');
        Route::get('/subscribers', [MitiUserAccessController::class, 'subscribers'])->name('subscribers.index');

        Route::get('/broadcasts', [MitiBroadcastController::class, 'index'])->name('broadcasts.index');
        Route::post('/broadcasts', [MitiBroadcastController::class, 'store'])->middleware('throttle:10,1')->name('broadcasts.store');
        Route::get('/broadcasts/{broadcast}', [MitiBroadcastController::class, 'show'])->whereNumber('broadcast')->name('broadcasts.show');
    });
});
