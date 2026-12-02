<?php

use App\Http\Middleware\CachePublicResponse;
use App\Http\Middleware\EnsureCustomerIsActive;
use App\Http\Middleware\EnsurePasswordChanged;
use App\Http\Middleware\EnsurePromoterApproved;
use App\Http\Middleware\EnsureSpace;
use App\Http\Middleware\EnsureStaffPasswordChanged;
use App\Http\Middleware\EnsureTwoFactorEnrolled;
use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\RejectInvalidJson;
use App\Http\Middleware\ResolveStaffDevice;
use App\Http\Middleware\SecurityHeaders;
use App\Models\BoardingPoint;
use App\Models\Event;
use App\Models\Mission;
use App\Models\Order;
use App\Models\Pass;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;
use Laravel\Sanctum\Http\Middleware\CheckForAnyAbility;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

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
            'customer.active' => EnsureCustomerIsActive::class,
            'staff.device' => ResolveStaffDevice::class,
            'staff.password' => EnsureStaffPasswordChanged::class,
            'cache.public' => CachePublicResponse::class,
        ]);

        $middleware->append(SecurityHeaders::class);
        $middleware->appendToGroup('api', RejectInvalidJson::class);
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

        // API : 404 en français avec un code stable, sans nom de classe interne (« No query results for model … »).
        $exceptions->render(function (NotFoundHttpException $exception, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }

            $model = $exception->getPrevious() instanceof ModelNotFoundException ? $exception->getPrevious()->getModel() : null;

            [$message, $code] = match ($model) {
                Event::class => ['Événement introuvable ou pas en vente sur l\'application : prenez son identifiant dans GET /events.', 'EVENT_NOT_FOUND'],
                Order::class => ['Commande introuvable : vérifiez la référence CMD-….', 'ORDER_NOT_FOUND'],
                Pass::class => ['Pass introuvable : vérifiez le code ET-….', 'PASS_NOT_FOUND'],
                Mission::class => ['Mission introuvable.', 'MISSION_NOT_FOUND'],
                BoardingPoint::class => ['Point d\'embarquement introuvable pour cet événement.', 'BOARDING_POINT_NOT_FOUND'],
                default => [$model === null ? '' : 'Élément introuvable.', 'NOT_FOUND'],
            };

            // 404 volontaire avec son propre message (abort(404, '…')) : il est gardé ; sinon message générique.
            if ($message === '') {
                $own = $exception->getMessage();
                $message = $own !== '' && ! str_starts_with($own, 'The route ') ? $own : 'Introuvable : adresse inconnue, ou élément qui n\'appartient pas à ce compte.';
            }

            return response()->json(['message' => $message, 'code' => $code], 404);
        });
    })->create();
