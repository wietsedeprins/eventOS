<?php

use EventOS\Modules\Billing\Http\Middleware\RequireModule;
use EventOS\Modules\Edge\Http\Middleware\AuthenticateLocalServer;
use EventOS\Modules\Identity\Http\Middleware\EnsurePlatformAdmin;
use EventOS\Modules\Identity\Http\Middleware\EnsureUserIsActive;
use EventOS\Modules\Identity\Http\Middleware\EnsureVisitor;
use EventOS\Modules\Tenancy\Http\Middleware\ResolveOrganization;
use EventOS\Modules\WhiteLabel\Http\Middleware\BindCustomDomain;
use EventOS\Shared\Http\Middleware\AssignRequestId;
use EventOS\Shared\Http\Middleware\SecurityHeaders;
use EventOS\Shared\Http\ProblemDetails;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // BindCustomDomain before the api group: Sanctum reads the stateful domains it adds.
        $middleware->prepend([AssignRequestId::class, SecurityHeaders::class, BindCustomDomain::class]);

        // First-party SPAs (organizer portal, platform admin) authenticate with a session
        // cookie + CSRF token (Sanctum stateful). Other clients keep using bearer tokens.
        $middleware->statefulApi();

        $middleware->alias([
            'active' => EnsureUserIsActive::class,
            'tenant' => ResolveOrganization::class,
            'platform.admin' => EnsurePlatformAdmin::class,
            'visitor' => EnsureVisitor::class,
            'edge' => AuthenticateLocalServer::class,
            'module' => RequireModule::class,
        ]);

        // The tenant context MUST be bound before route model binding, so that every
        // bound model ({event}, {member}, ...) is resolved inside the tenant scope.
        $middleware->prependToPriorityList(SubstituteBindings::class, EnsureUserIsActive::class);
        $middleware->prependToPriorityList(SubstituteBindings::class, ResolveOrganization::class);
        // {wallet} is resolved for the authenticated visitor only.
        $middleware->prependToPriorityList(SubstituteBindings::class, EnsureVisitor::class);
        // Edge API: the local server's tenant is bound before any model is resolved.
        $middleware->prependToPriorityList(SubstituteBindings::class, AuthenticateLocalServer::class);

        // API-only: never redirect unauthenticated requests to a login page.
        $middleware->redirectGuestsTo(fn (Request $request) => null);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
        ProblemDetails::register($exceptions);
    })->create();
