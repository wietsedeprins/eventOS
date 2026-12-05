<?php

/*
|--------------------------------------------------------------------------
| EventOS API v1
|--------------------------------------------------------------------------
| Boundaries (docs/API.md):
|  - auth / public invitations  → unauthenticated, strictly rate limited
|  - me, organizations          → authenticated user
|  - organizations/{organization}/* → Organizer boundary, tenant-scoped ('tenant' middleware)
|  - admin/*                    → Platform Admin boundary ('platform.admin' middleware)
|  - public/*                   → public event catalogue + snapshot keys (visitor app)
|  - webhooks/payments/{p}      → payment provider notifications (signature-verified, no token)
|  - edge/*                     → EventOS Local Server boundary: local server token only ('edge'
|                                 middleware); limited to the server's event (docs/OFFLINE-PROTOCOL.md)
|  - visitor/*                  → Visitor boundary: visitor tokens only ('visitor' middleware);
|                                 {wallet} only resolves wallets of the authenticated visitor
*/

use EventOS\Modules\Audit\Http\Controllers\AuditLogController;
use EventOS\Modules\Billing\Http\Controllers\Admin\AdminPlanController;
use EventOS\Modules\Billing\Http\Controllers\Admin\AdminSubscriptionController;
use EventOS\Modules\Billing\Http\Controllers\SubscriptionController;
use EventOS\Modules\Catalog\Http\Controllers\ProductCategoryController;
use EventOS\Modules\Catalog\Http\Controllers\ProductController;
use EventOS\Modules\Edge\Http\Controllers\Edge\EdgeController;
use EventOS\Modules\Edge\Http\Controllers\Edge\EnrollmentController;
use EventOS\Modules\Edge\Http\Controllers\Organizer\EdgeManagementController;
use EventOS\Modules\Events\Http\Controllers\Admin\AdminEventController;
use EventOS\Modules\Events\Http\Controllers\EventController;
use EventOS\Modules\Events\Http\Controllers\EventMemberController;
use EventOS\Modules\Events\Http\Controllers\PublicEventController;
use EventOS\Modules\Experience\Http\Controllers\InfoController;
use EventOS\Modules\Experience\Http\Controllers\NewsController;
use EventOS\Modules\Experience\Http\Controllers\ProgramController;
use EventOS\Modules\Experience\Http\Controllers\PublicContentController;
use EventOS\Modules\Experience\Http\Controllers\PushDeviceController;
use EventOS\Modules\Experience\Http\Controllers\SettingsController;
use EventOS\Modules\Identity\Http\Controllers\Admin\AdminUserController;
use EventOS\Modules\Identity\Http\Controllers\Auth\AuthController;
use EventOS\Modules\Identity\Http\Controllers\Auth\PasswordResetController;
use EventOS\Modules\Identity\Http\Controllers\MeController;
use EventOS\Modules\Identity\Http\Controllers\Visitor\VisitorAuthController;
use EventOS\Modules\Identity\Http\Controllers\Visitor\VisitorPasswordResetController;
use EventOS\Modules\Identity\Http\Controllers\Visitor\VisitorProfileController;
use EventOS\Modules\Payments\Http\Controllers\Organizer\FinanceController;
use EventOS\Modules\Payments\Http\Controllers\Organizer\RefundController;
use EventOS\Modules\Payments\Http\Controllers\PaymentWebhookController;
use EventOS\Modules\Payments\Http\Controllers\VisitorRefundController;
use EventOS\Modules\Platform\Http\Controllers\Admin\AdminSettingsController;
use EventOS\Modules\Platform\Http\Controllers\Admin\AdminStatsController;
use EventOS\Modules\Platform\Http\Controllers\PlatformInfoController;
use EventOS\Modules\Pos\Http\Controllers\PointOfSaleController;
use EventOS\Modules\Pos\Http\Controllers\PosController;
use EventOS\Modules\Pos\Http\Controllers\PosPinController;
use EventOS\Modules\Pos\Http\Controllers\SaleController;
use EventOS\Modules\Pos\Http\Controllers\TerminalAssignmentController;
use EventOS\Modules\Tenancy\Http\Controllers\Admin\AdminOrganizationController;
use EventOS\Modules\Tenancy\Http\Controllers\BrandingController;
use EventOS\Modules\Tenancy\Http\Controllers\DashboardController;
use EventOS\Modules\Tenancy\Http\Controllers\InvitationController;
use EventOS\Modules\Tenancy\Http\Controllers\MemberController;
use EventOS\Modules\Tenancy\Http\Controllers\OrganizationController;
use EventOS\Modules\Tenancy\Http\Controllers\RoleController;
use EventOS\Modules\Wallet\Http\Controllers\Organizer\EventWalletController;
use EventOS\Modules\Wallet\Http\Controllers\PublicKeyController;
use EventOS\Modules\Wallet\Http\Controllers\ReservationController;
use EventOS\Modules\Wallet\Http\Controllers\TopupController;
use EventOS\Modules\Wallet\Http\Controllers\WalletController;
use EventOS\Modules\Wallet\Http\Controllers\WalletQrController;
use EventOS\Modules\Wallet\Http\Controllers\WalletTransactionController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->middleware('throttle:api')->group(function (): void {

    // --- Authentication (public) -------------------------------------------------
    Route::prefix('auth')->name('auth.')->group(function (): void {
        Route::post('register', [AuthController::class, 'register'])->middleware('throttle:register')->name('register');
        Route::post('login', [AuthController::class, 'login'])->middleware('throttle:login')->name('login');
        Route::post('forgot-password', [PasswordResetController::class, 'forgot'])->middleware('throttle:password-reset')->name('password.forgot');
        Route::post('reset-password', [PasswordResetController::class, 'reset'])->middleware('throttle:password-reset')->name('password.reset');

        Route::middleware(['auth:sanctum', 'active'])->group(function (): void {
            Route::post('logout', [AuthController::class, 'logout'])->name('logout');
            Route::post('logout-all', [AuthController::class, 'logoutAll'])->name('logout-all');
        });
    });

    // --- Public platform information (name, registration enabled, announcement) ---
    Route::get('platform', PlatformInfoController::class)->name('platform');

    // --- Public catalogue for the visitor app ------------------------------------
    Route::prefix('public')->name('public.')->group(function (): void {
        Route::get('events', [PublicEventController::class, 'index'])->name('events.index');
        Route::get('events/{event}', [PublicEventController::class, 'show'])->name('events.show');
        Route::get('keys', PublicKeyController::class)->name('keys');

        // Event experience: offline content bundle (ETag) and anonymous push registration
        Route::get('events/{event}/content', PublicContentController::class)->middleware('throttle:event-content')->name('events.content');
        Route::post('push-devices', [PushDeviceController::class, 'store'])->middleware('throttle:push-register')->name('push-devices.store');
        Route::patch('push-devices/{pushDevice}', [PushDeviceController::class, 'update'])->middleware('throttle:push-register')->name('push-devices.update');
        Route::delete('push-devices/{pushDevice}', [PushDeviceController::class, 'destroy'])->name('push-devices.destroy');
        Route::put('push-devices/{pushDevice}/subscriptions/{event}', [PushDeviceController::class, 'subscribe'])->middleware('throttle:push-register')->name('push-devices.subscriptions.update');
        Route::delete('push-devices/{pushDevice}/subscriptions/{event}', [PushDeviceController::class, 'unsubscribe'])->name('push-devices.subscriptions.destroy');
    });

    // --- Visitor boundary (visitor app) ------------------------------------------
    Route::prefix('visitor')->name('visitor.')->group(function (): void {
        Route::prefix('auth')->name('auth.')->group(function (): void {
            Route::post('register', [VisitorAuthController::class, 'register'])->middleware('throttle:register')->name('register');
            Route::post('login', [VisitorAuthController::class, 'login'])->middleware('throttle:login')->name('login');
            Route::post('refresh', [VisitorAuthController::class, 'refresh'])->middleware('throttle:visitor-refresh')->name('refresh');
            Route::post('forgot-password', [VisitorPasswordResetController::class, 'forgot'])->middleware('throttle:password-reset')->name('password.forgot');
            Route::post('reset-password', [VisitorPasswordResetController::class, 'reset'])->middleware('throttle:password-reset')->name('password.reset');
            Route::post('logout', [VisitorAuthController::class, 'logout'])->middleware(['auth:sanctum', 'visitor'])->name('logout');
        });

        Route::middleware(['auth:sanctum', 'visitor'])->group(function (): void {
            Route::get('me', [VisitorProfileController::class, 'show'])->name('me.show');
            Route::patch('me', [VisitorProfileController::class, 'update'])->name('me.update');
            Route::put('me/password', [VisitorProfileController::class, 'changePassword'])->name('me.password');
            Route::get('me/devices', [VisitorProfileController::class, 'devices'])->name('me.devices');
            Route::delete('me/devices/{device}', [VisitorProfileController::class, 'revokeDevice'])->name('me.devices.revoke');

            Route::post('events/{event}/wallet', [WalletController::class, 'select'])->middleware('throttle:visitor-wallet-write')->name('events.wallet');
            Route::get('wallets', [WalletController::class, 'index'])->name('wallets.index');
            Route::get('wallets/{wallet}', [WalletController::class, 'show'])->name('wallets.show');
            Route::get('wallets/{wallet}/transactions', [WalletTransactionController::class, 'index'])->name('wallets.transactions');
            Route::post('wallets/{wallet}/topups', [TopupController::class, 'store'])->middleware('throttle:visitor-wallet-write')->name('wallets.topups.store');
            Route::get('wallets/{wallet}/topups/{topup}', [TopupController::class, 'show'])->whereUuid('topup')->name('wallets.topups.show');
            Route::get('wallets/{wallet}/refunds', [VisitorRefundController::class, 'index'])->name('wallets.refunds.index');
            Route::post('wallets/{wallet}/refunds', [VisitorRefundController::class, 'store'])->middleware('throttle:visitor-wallet-write')->name('wallets.refunds.store');
            Route::get('wallets/{wallet}/reservations', [ReservationController::class, 'index'])->name('wallets.reservations.index');
            Route::post('wallets/{wallet}/reservations', [ReservationController::class, 'store'])->middleware('throttle:visitor-wallet-write')->name('wallets.reservations.store');
            Route::post('wallets/{wallet}/reservations/{reservation}/release', [ReservationController::class, 'release'])->whereUuid('reservation')->middleware('throttle:visitor-wallet-write')->name('wallets.reservations.release');
            Route::get('wallets/{wallet}/qr', [WalletQrController::class, 'show'])->name('wallets.qr.show');
            Route::post('wallets/{wallet}/qr', [WalletQrController::class, 'store'])->middleware('throttle:visitor-wallet-write')->name('wallets.qr.store');
            Route::post('wallets/{wallet}/qr/block', [WalletQrController::class, 'block'])->middleware('throttle:visitor-wallet-write')->name('wallets.qr.block');
        });
    });

    // --- Edge boundary (EventOS Local Server) ------------------------------------
    Route::prefix('edge')->name('edge.')->withoutMiddleware('throttle:api')->group(function (): void {
        Route::post('enroll', EnrollmentController::class)->middleware('throttle:edge-enroll')->name('enroll');

        Route::middleware(['edge', 'throttle:edge'])->group(function (): void {
            Route::get('config', [EdgeController::class, 'config'])->name('config');
            Route::post('devices/enroll', [EdgeController::class, 'enrollDevice'])->name('devices.enroll');
            Route::get('allocations', [EdgeController::class, 'allocations'])->name('allocations.index');
            Route::post('allocations', [EdgeController::class, 'allocate'])->name('allocations.store');
            Route::post('allocations/{allocation}/release', [EdgeController::class, 'release'])->whereUuid('allocation')->name('allocations.release');
            Route::post('sync/batches', [EdgeController::class, 'sync'])->name('sync.batches');
            Route::post('heartbeat', [EdgeController::class, 'heartbeat'])->name('heartbeat');
            Route::get('reconciliation', [EdgeController::class, 'reconciliation'])->name('reconciliation');
        });
    });

    // --- Invitations (public, token is the credential) ---------------------------
    // --- Payment provider webhooks (authenticated by signature) -------------------
    Route::post('webhooks/payments/{provider}', PaymentWebhookController::class)
        ->where('provider', '[a-z0-9_]{2,32}')->withoutMiddleware('throttle:api')->middleware('throttle:payment-webhooks')->name('webhooks.payments');

    Route::prefix('invitations')->name('invitations.')->middleware('throttle:invitations')->group(function (): void {
        Route::post('preview', [InvitationController::class, 'preview'])->name('preview');
        Route::post('register', [InvitationController::class, 'register'])->name('register');
    });

    Route::middleware(['auth:sanctum', 'active'])->group(function (): void {

        // --- Authenticated user ---------------------------------------------------
        Route::get('me', [MeController::class, 'show'])->name('me.show');
        Route::patch('me', [MeController::class, 'update'])->name('me.update');
        Route::put('me/password', [MeController::class, 'changePassword'])->name('me.password');
        Route::put('me/pos-pin', [PosPinController::class, 'update'])->middleware('throttle:pos-pin')->name('me.pos-pin.update');
        Route::delete('me/pos-pin', [PosPinController::class, 'destroy'])->name('me.pos-pin.destroy');
        Route::get('me/organizations', [OrganizationController::class, 'mine'])->name('me.organizations');

        Route::post('organizations', [OrganizationController::class, 'store'])->middleware('throttle:create-organization')->name('organizations.store');
        Route::post('invitations/accept', [InvitationController::class, 'accept'])->name('invitations.accept');

        // --- Organizer boundary (tenant-scoped) -----------------------------------
        Route::prefix('organizations/{organization}')->middleware('tenant')->name('organizations.')->group(function (): void {
            Route::get('/', [OrganizationController::class, 'show'])->name('show');
            Route::patch('/', [OrganizationController::class, 'update'])->name('update');

            Route::get('dashboard', DashboardController::class)->name('dashboard');

            Route::get('branding', [BrandingController::class, 'show'])->name('branding.show');
            Route::patch('branding', [BrandingController::class, 'update'])->name('branding.update');
            Route::post('branding/logo', [BrandingController::class, 'uploadLogo'])->name('branding.logo.store');
            Route::delete('branding/logo', [BrandingController::class, 'deleteLogo'])->name('branding.logo.destroy');

            Route::get('roles', [RoleController::class, 'index'])->name('roles.index');

            Route::get('members', [MemberController::class, 'index'])->name('members.index');
            Route::patch('members/{member}', [MemberController::class, 'update'])->name('members.update');
            Route::delete('members/{member}', [MemberController::class, 'destroy'])->name('members.destroy');

            Route::get('invitations', [InvitationController::class, 'index'])->name('invitations.index');
            Route::post('invitations', [InvitationController::class, 'store'])->name('invitations.store');
            Route::delete('invitations/{invitation}', [InvitationController::class, 'destroy'])->name('invitations.destroy');

            Route::get('subscription', [SubscriptionController::class, 'show'])->name('subscription.show');
            Route::get('audit-logs', [AuditLogController::class, 'index'])->name('audit-logs.index');

            Route::get('events', [EventController::class, 'index'])->name('events.index');
            Route::post('events', [EventController::class, 'store'])->name('events.store');
            Route::get('events/{event}', [EventController::class, 'show'])->name('events.show');
            Route::patch('events/{event}', [EventController::class, 'update'])->name('events.update');
            Route::delete('events/{event}', [EventController::class, 'destroy'])->name('events.destroy');
            Route::post('events/{event}/status', [EventController::class, 'changeStatus'])->name('events.status');

            Route::get('events/{event}/members', [EventMemberController::class, 'index'])->name('events.members.index');
            Route::post('events/{event}/members', [EventMemberController::class, 'store'])->name('events.members.store');
            Route::patch('events/{event}/members/{eventMember}', [EventMemberController::class, 'update'])->name('events.members.update');
            Route::delete('events/{event}/members/{eventMember}', [EventMemberController::class, 'destroy'])->name('events.members.destroy');

            // Cashless: wallets, sales, refunds, finance ({eventWallet}: the global {wallet} binding is visitor-only)
            Route::get('events/{event}/wallets', [EventWalletController::class, 'index'])->name('events.wallets.index');
            Route::post('events/{event}/wallets/lookup', [EventWalletController::class, 'lookup'])->name('events.wallets.lookup');
            Route::get('events/{event}/wallets/{eventWallet}', [EventWalletController::class, 'show'])->whereUuid('eventWallet')->name('events.wallets.show');
            Route::get('events/{event}/wallets/{eventWallet}/transactions', [EventWalletController::class, 'transactions'])->whereUuid('eventWallet')->name('events.wallets.transactions');
            Route::post('events/{event}/wallets/{eventWallet}/block', [EventWalletController::class, 'block'])->whereUuid('eventWallet')->name('events.wallets.block');
            Route::post('events/{event}/wallets/{eventWallet}/unblock', [EventWalletController::class, 'unblock'])->whereUuid('eventWallet')->name('events.wallets.unblock');
            Route::post('events/{event}/wallets/{eventWallet}/topups', [EventWalletController::class, 'topup'])->whereUuid('eventWallet')->name('events.wallets.topups.store');
            Route::post('events/{event}/wallets/{eventWallet}/refunds', [RefundController::class, 'wallet'])->whereUuid('eventWallet')->name('events.wallets.refunds.store');
            Route::get('events/{event}/refunds', [RefundController::class, 'index'])->name('events.refunds.index');
            Route::get('events/{event}/finance/report', [FinanceController::class, 'report'])->name('events.finance.report');
            Route::get('events/{event}/finance/revenue', [FinanceController::class, 'revenue'])->name('events.finance.revenue');

            // Product catalog (event.catalog.view / event.catalog.manage)
            Route::get('events/{event}/product-categories', [ProductCategoryController::class, 'index'])->name('events.product-categories.index');
            Route::post('events/{event}/product-categories', [ProductCategoryController::class, 'store'])->name('events.product-categories.store');
            Route::patch('events/{event}/product-categories/{category}', [ProductCategoryController::class, 'update'])->whereUuid('category')->name('events.product-categories.update');
            Route::delete('events/{event}/product-categories/{category}', [ProductCategoryController::class, 'destroy'])->whereUuid('category')->name('events.product-categories.destroy');
            Route::get('events/{event}/products', [ProductController::class, 'index'])->name('events.products.index');
            Route::post('events/{event}/products', [ProductController::class, 'store'])->name('events.products.store');
            Route::get('events/{event}/products/{product}', [ProductController::class, 'show'])->whereUuid('product')->name('events.products.show');
            Route::patch('events/{event}/products/{product}', [ProductController::class, 'update'])->whereUuid('product')->name('events.products.update');
            Route::post('events/{event}/products/{product}/activate', [ProductController::class, 'activate'])->whereUuid('product')->name('events.products.activate');
            Route::post('events/{event}/products/{product}/deactivate', [ProductController::class, 'deactivate'])->whereUuid('product')->name('events.products.deactivate');
            Route::get('events/{event}/products/{product}/prices', [ProductController::class, 'prices'])->whereUuid('product')->name('events.products.prices.index');
            Route::post('events/{event}/products/{product}/prices', [ProductController::class, 'setPrice'])->whereUuid('product')->name('events.products.prices.store');
            Route::delete('events/{event}/products/{product}/prices/points-of-sale/{pointOfSale}', [ProductController::class, 'removePriceOverride'])->whereUuid(['product', 'pointOfSale'])->name('events.products.prices.override.destroy');

            // Points of sale, terminals and staff assignments (event.pos.manage)
            Route::get('events/{event}/points-of-sale', [PointOfSaleController::class, 'index'])->name('events.points-of-sale.index');
            Route::post('events/{event}/points-of-sale', [PointOfSaleController::class, 'store'])->name('events.points-of-sale.store');
            Route::get('events/{event}/points-of-sale/{pointOfSale}', [PointOfSaleController::class, 'show'])->whereUuid('pointOfSale')->name('events.points-of-sale.show');
            Route::patch('events/{event}/points-of-sale/{pointOfSale}', [PointOfSaleController::class, 'update'])->whereUuid('pointOfSale')->name('events.points-of-sale.update');
            Route::get('events/{event}/points-of-sale/{pointOfSale}/products', [PointOfSaleController::class, 'products'])->whereUuid('pointOfSale')->name('events.points-of-sale.products.index');
            Route::put('events/{event}/points-of-sale/{pointOfSale}/products', [PointOfSaleController::class, 'syncProducts'])->whereUuid('pointOfSale')->name('events.points-of-sale.products.sync');
            Route::put('events/{event}/points-of-sale/{pointOfSale}/products/{product}', [PointOfSaleController::class, 'attachProduct'])->whereUuid(['pointOfSale', 'product'])->name('events.points-of-sale.products.attach');
            Route::delete('events/{event}/points-of-sale/{pointOfSale}/products/{product}', [PointOfSaleController::class, 'detachProduct'])->whereUuid(['pointOfSale', 'product'])->name('events.points-of-sale.products.detach');
            Route::get('events/{event}/points-of-sale/{pointOfSale}/terminals', [PointOfSaleController::class, 'terminals'])->whereUuid('pointOfSale')->name('events.points-of-sale.terminals.index');
            Route::post('events/{event}/points-of-sale/{pointOfSale}/terminals', [PointOfSaleController::class, 'storeTerminal'])->whereUuid('pointOfSale')->name('events.points-of-sale.terminals.store');
            Route::patch('events/{event}/terminals/{terminal}', [PointOfSaleController::class, 'updateTerminal'])->whereUuid('terminal')->name('events.terminals.update');
            Route::get('events/{event}/terminal-assignments', [TerminalAssignmentController::class, 'index'])->name('events.terminal-assignments.index');
            Route::post('events/{event}/terminal-assignments', [TerminalAssignmentController::class, 'store'])->name('events.terminal-assignments.store');
            Route::delete('events/{event}/terminal-assignments/{assignment}', [TerminalAssignmentController::class, 'destroy'])->whereUuid('assignment')->name('events.terminal-assignments.destroy');

            // Cash register (assigned staff; prices computed server-side)
            Route::get('events/{event}/pos/terminals', [PosController::class, 'terminals'])->name('events.pos.terminals');
            Route::get('events/{event}/pos/terminals/{terminal}/catalog', [PosController::class, 'catalog'])->whereUuid('terminal')->name('events.pos.catalog');
            Route::post('events/{event}/pos/terminals/{terminal}/cart', [PosController::class, 'cart'])->whereUuid('terminal')->name('events.pos.cart');
            Route::post('events/{event}/pos/terminals/{terminal}/sales', [PosController::class, 'checkout'])->whereUuid('terminal')->name('events.pos.sales.store');
            Route::get('events/{event}/pos/terminals/{terminal}/sales', [PosController::class, 'sales'])->whereUuid('terminal')->name('events.pos.sales.index');

            // Sales history, receipts, void and refund
            Route::get('events/{event}/sales', [SaleController::class, 'index'])->name('events.sales.index');
            Route::get('events/{event}/sales/{sale}', [SaleController::class, 'show'])->whereUuid('sale')->name('events.sales.show');
            Route::post('events/{event}/sales/{sale}/void', [SaleController::class, 'void'])->whereUuid('sale')->name('events.sales.void');
            Route::post('events/{event}/sales/{sale}/refunds', [SaleController::class, 'refund'])->whereUuid('sale')->name('events.sales.refunds.store');

            // Event network: local servers, POS devices, offline policy and offline payments (event.pos.manage)
            Route::get('events/{event}/edge/servers', [EdgeManagementController::class, 'servers'])->name('events.edge.servers.index');
            Route::post('events/{event}/edge/servers', [EdgeManagementController::class, 'storeServer'])->name('events.edge.servers.store');
            Route::post('events/{event}/edge/servers/{server}/revoke', [EdgeManagementController::class, 'revokeServer'])->whereUuid('server')->name('events.edge.servers.revoke');
            Route::get('events/{event}/edge/devices', [EdgeManagementController::class, 'devices'])->name('events.edge.devices.index');
            Route::post('events/{event}/edge/devices', [EdgeManagementController::class, 'storeDevice'])->name('events.edge.devices.store');
            Route::post('events/{event}/edge/devices/{device}/revoke', [EdgeManagementController::class, 'revokeDevice'])->whereUuid('device')->name('events.edge.devices.revoke');
            Route::get('events/{event}/edge/policy', [EdgeManagementController::class, 'policy'])->name('events.edge.policy.show');
            Route::put('events/{event}/edge/policy', [EdgeManagementController::class, 'updatePolicy'])->name('events.edge.policy.update');
            Route::get('events/{event}/edge/status', [EdgeManagementController::class, 'status'])->name('events.edge.status');
            Route::get('events/{event}/edge/transactions', [EdgeManagementController::class, 'transactions'])->name('events.edge.transactions.index');
            Route::post('events/{event}/edge/transactions/{transaction}/resolve', [EdgeManagementController::class, 'resolve'])->whereUuid('transaction')->name('events.edge.transactions.resolve');
            Route::get('events/{event}/edge/sync-status', [EdgeManagementController::class, 'syncStatus'])->name('events.edge.sync-status');
            Route::get('events/{event}/edge/anomalies', [EdgeManagementController::class, 'anomalies'])->name('events.edge.anomalies.index');
            Route::get('events/{event}/edge/anomalies/{anomaly}', [EdgeManagementController::class, 'anomalyDetail'])->whereUuid('anomaly')->name('events.edge.anomalies.show');
            Route::post('events/{event}/edge/anomalies/{anomaly}/resolve', [EdgeManagementController::class, 'resolveAnomaly'])->whereUuid('anomaly')->name('events.edge.anomalies.resolve');
            Route::post('events/{event}/edge/allocations/{allocation}/recall', [EdgeManagementController::class, 'recall'])->whereUuid('allocation')->name('events.edge.allocations.recall');

            // Event experience: visitor app content (view: event.view, changes: event.content.manage)
            Route::get('events/{event}/experience', [SettingsController::class, 'show'])->name('events.experience.show');
            Route::patch('events/{event}/experience', [SettingsController::class, 'update'])->name('events.experience.update');
            Route::post('events/{event}/experience/logo', [SettingsController::class, 'uploadLogo'])->name('events.experience.logo.store');
            Route::delete('events/{event}/experience/logo', [SettingsController::class, 'deleteLogo'])->name('events.experience.logo.destroy');
            Route::get('events/{event}/program', [ProgramController::class, 'index'])->name('events.program.index');
            Route::post('events/{event}/stages', [ProgramController::class, 'storeStage'])->name('events.stages.store');
            Route::patch('events/{event}/stages/{stage}', [ProgramController::class, 'updateStage'])->name('events.stages.update');
            Route::delete('events/{event}/stages/{stage}', [ProgramController::class, 'destroyStage'])->name('events.stages.destroy');
            Route::post('events/{event}/artists', [ProgramController::class, 'storeArtist'])->name('events.artists.store');
            Route::patch('events/{event}/artists/{artist}', [ProgramController::class, 'updateArtist'])->name('events.artists.update');
            Route::delete('events/{event}/artists/{artist}', [ProgramController::class, 'destroyArtist'])->name('events.artists.destroy');
            Route::post('events/{event}/artists/{artist}/image', [ProgramController::class, 'uploadArtistImage'])->name('events.artists.image.store');
            Route::delete('events/{event}/artists/{artist}/image', [ProgramController::class, 'deleteArtistImage'])->name('events.artists.image.destroy');
            Route::post('events/{event}/performances', [ProgramController::class, 'storePerformance'])->name('events.performances.store');
            Route::patch('events/{event}/performances/{performance}', [ProgramController::class, 'updatePerformance'])->name('events.performances.update');
            Route::delete('events/{event}/performances/{performance}', [ProgramController::class, 'destroyPerformance'])->name('events.performances.destroy');
            Route::get('events/{event}/info', [InfoController::class, 'index'])->name('events.info.index');
            Route::post('events/{event}/info/reorder', [InfoController::class, 'reorder'])->name('events.info.reorder');
            Route::post('events/{event}/info-pages', [InfoController::class, 'storeInfo'])->name('events.info-pages.store');
            Route::patch('events/{event}/info-pages/{infoPage}', [InfoController::class, 'updateInfo'])->name('events.info-pages.update');
            Route::delete('events/{event}/info-pages/{infoPage}', [InfoController::class, 'destroyInfo'])->name('events.info-pages.destroy');
            Route::post('events/{event}/faq', [InfoController::class, 'storeFaq'])->name('events.faq.store');
            Route::patch('events/{event}/faq/{faq}', [InfoController::class, 'updateFaq'])->name('events.faq.update');
            Route::delete('events/{event}/faq/{faq}', [InfoController::class, 'destroyFaq'])->name('events.faq.destroy');
            Route::get('events/{event}/news', [NewsController::class, 'index'])->name('events.news.index');
            Route::post('events/{event}/news', [NewsController::class, 'store'])->name('events.news.store');
            Route::patch('events/{event}/news/{news}', [NewsController::class, 'update'])->name('events.news.update');
            Route::delete('events/{event}/news/{news}', [NewsController::class, 'destroy'])->name('events.news.destroy');
            Route::get('events/{event}/push', [NewsController::class, 'pushes'])->name('events.push.index');
            Route::post('events/{event}/push', [NewsController::class, 'sendPush'])->name('events.push.store');

            Route::get('finance/reconciliations', [FinanceController::class, 'reconciliations'])->name('finance.reconciliations.index');
            Route::get('finance/revenue', [FinanceController::class, 'organizationRevenue'])->name('finance.revenue');
            Route::get('finance/discrepancies', [FinanceController::class, 'discrepancies'])->name('finance.discrepancies.index');
            Route::post('finance/discrepancies/{discrepancy}/resolve', [FinanceController::class, 'resolveDiscrepancy'])->whereUuid('discrepancy')->name('finance.discrepancies.resolve');
            Route::post('finance/reconciliations', [FinanceController::class, 'reconcile'])->name('finance.reconciliations.store');
            Route::get('finance/reconciliations/{reconciliation}', [FinanceController::class, 'reconciliation'])->whereUuid('reconciliation')->name('finance.reconciliations.show');
        });

        // --- Platform Admin boundary ----------------------------------------------
        Route::prefix('admin')->middleware('platform.admin')->name('admin.')->group(function (): void {
            Route::get('stats', AdminStatsController::class)->name('stats');
            Route::get('settings', [AdminSettingsController::class, 'show'])->name('settings.show');
            Route::patch('settings', [AdminSettingsController::class, 'update'])->name('settings.update');

            Route::get('events', [AdminEventController::class, 'index'])->name('events.index');
            Route::get('subscriptions', [AdminSubscriptionController::class, 'all'])->name('subscriptions.index');

            Route::get('organizations', [AdminOrganizationController::class, 'index'])->name('organizations.index');
            Route::post('organizations', [AdminOrganizationController::class, 'store'])->name('organizations.store');
            Route::get('organizations/{organization}', [AdminOrganizationController::class, 'show'])->name('organizations.show');
            Route::post('organizations/{organization}/status', [AdminOrganizationController::class, 'changeStatus'])->name('organizations.status');
            Route::get('organizations/{organization}/subscriptions', [AdminSubscriptionController::class, 'index'])->name('organizations.subscriptions.index');
            Route::post('organizations/{organization}/subscriptions', [AdminSubscriptionController::class, 'store'])->name('organizations.subscriptions.store');

            Route::get('plans', [AdminPlanController::class, 'index'])->name('plans.index');
            Route::post('plans', [AdminPlanController::class, 'store'])->name('plans.store');
            Route::patch('plans/{plan}', [AdminPlanController::class, 'update'])->name('plans.update');

            Route::get('users', [AdminUserController::class, 'index'])->name('users.index');
            Route::get('users/{user}', [AdminUserController::class, 'show'])->name('users.show');
            Route::post('users/{user}/status', [AdminUserController::class, 'changeStatus'])->name('users.status');

            Route::get('audit-logs', [AuditLogController::class, 'adminIndex'])->name('audit-logs.index');
        });
    });
});
