<?php

use App\Http\Middleware\CachePublicResponse;
use App\Http\Middleware\EnsurePasswordChanged;
use App\Http\Middleware\EnsurePromoterApproved;
use App\Http\Middleware\EnsureSpace;
use App\Http\Middleware\EnsureStaffPasswordChanged;
use App\Http\Middleware\EnsureTwoFactorEnrolled;
use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\ResolveStaffDevice;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;
use Laravel\Sanctum\Http\Middleware\CheckForAnyAbility;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'abilities' => CheckAbilities::class,
            'ability' => CheckForAnyAbility::class,
            'space' => EnsureSpace::class,
            'two-factor.enrolled' => EnsureTwoFactorEnrolled::class,
            'password.changed' => EnsurePasswordChanged::class,
            'promoter.approved' => EnsurePromoterApproved::class,
            'active' => EnsureUserIsActive::class,
            'staff.device' => ResolveStaffDevice::class,
            'staff.password' => EnsureStaffPasswordChanged::class,
            'cache.public' => CachePublicResponse::class,
        ]);

        $middleware->append(SecurityHeaders::class);
        $middleware->throttleApi();

        // Derrière un répartiteur de charge ou un proxy TLS (TRUSTED_PROXIES=* ou liste d'adresses).
        if (is_string(env('TRUSTED_PROXIES')) && env('TRUSTED_PROXIES') !== '') {
            $middleware->trustProxies(at: env('TRUSTED_PROXIES') === '*' ? '*' : explode(',', (string) env('TRUSTED_PROXIES')));
        }

        // Espace spectateur → connexion par SMS ; espaces professionnels → connexion Fortify.
        $middleware->redirectGuestsTo(fn (Request $request) => $request->routeIs('site.*') ? route('site.login') : route('login'));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
