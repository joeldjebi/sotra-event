<?php

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use App\Models\Customer;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Spectateur suspendu par la console : coupé immédiatement, dans l'app (403 `ACCOUNT_DISABLED`) comme sur le site
 * (déconnexion et retour à l'écran de connexion).
 */
class EnsureCustomerIsActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $customer = $request->is('api/*') ? $request->user('sanctum') : Auth::guard('customer')->user();

        if ($customer instanceof Customer && $customer->isDisabled()) {
            if ($request->is('api/*')) {
                throw new ApiException('Votre compte est suspendu. Contactez le service client ACCES TRANS.', 'ACCOUNT_DISABLED', 403);
            }

            Auth::guard('customer')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('site.login')->with('flash', 'Votre compte est suspendu. Contactez le service client ACCES TRANS.');
        }

        return $next($request);
    }
}
