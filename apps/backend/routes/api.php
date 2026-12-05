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
|  - visitor/*                  → Visitor boundary: visitor tokens only ('visitor' middleware);
|                                 {wallet} only resolves wallets of the authenticated visitor
*/

use EventOS\Modules\Audit\Http\Controllers\AuditLogController;
use EventOS\Modules\Billing\Http\Controllers\Admin\AdminPlanController;
use EventOS\Modules\Billing\Http\Controllers\Admin\AdminSubscriptionController;
use EventOS\Modules\Billing\Http\Controllers\SubscriptionController;
use EventOS\Modules\Events\Http\Controllers\Admin\AdminEventController;
use EventOS\Modules\Events\Http\Controllers\EventController;
use EventOS\Modules\Events\Http\Controllers\EventMemberController;
use EventOS\Modules\Events\Http\Controllers\PublicEventController;
use EventOS\Modules\Identity\Http\Controllers\Admin\AdminUserController;
use EventOS\Modules\Identity\Http\Controllers\Auth\AuthController;
use EventOS\Modules\Identity\Http\Controllers\Auth\PasswordResetController;
use EventOS\Modules\Identity\Http\Controllers\MeController;
use EventOS\Modules\Identity\Http\Controllers\Visitor\VisitorAuthController;
use EventOS\Modules\Identity\Http\Controllers\Visitor\VisitorPasswordResetController;
use EventOS\Modules\Identity\Http\Controllers\Visitor\VisitorProfileController;
use EventOS\Modules\Platform\Http\Controllers\Admin\AdminSettingsController;
use EventOS\Modules\Platform\Http\Controllers\Admin\AdminStatsController;
use EventOS\Modules\Platform\Http\Controllers\PlatformInfoController;
use EventOS\Modules\Tenancy\Http\Controllers\Admin\AdminOrganizationController;
use EventOS\Modules\Tenancy\Http\Controllers\BrandingController;
use EventOS\Modules\Tenancy\Http\Controllers\DashboardController;
use EventOS\Modules\Tenancy\Http\Controllers\InvitationController;
use EventOS\Modules\Tenancy\Http\Controllers\MemberController;
use EventOS\Modules\Tenancy\Http\Controllers\OrganizationController;
use EventOS\Modules\Tenancy\Http\Controllers\RoleController;
use EventOS\Modules\Wallet\Http\Controllers\PublicKeyController;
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
            Route::get('wallets/{wallet}/qr', [WalletQrController::class, 'show'])->name('wallets.qr.show');
            Route::post('wallets/{wallet}/qr', [WalletQrController::class, 'store'])->middleware('throttle:visitor-wallet-write')->name('wallets.qr.store');
            Route::post('wallets/{wallet}/qr/block', [WalletQrController::class, 'block'])->middleware('throttle:visitor-wallet-write')->name('wallets.qr.block');
        });
    });

    // --- Invitations (public, token is the credential) ---------------------------
    Route::prefix('invitations')->name('invitations.')->middleware('throttle:invitations')->group(function (): void {
        Route::post('preview', [InvitationController::class, 'preview'])->name('preview');
        Route::post('register', [InvitationController::class, 'register'])->name('register');
    });

    Route::middleware(['auth:sanctum', 'active'])->group(function (): void {

        // --- Authenticated user ---------------------------------------------------
        Route::get('me', [MeController::class, 'show'])->name('me.show');
        Route::patch('me', [MeController::class, 'update'])->name('me.update');
        Route::put('me/password', [MeController::class, 'changePassword'])->name('me.password');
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
