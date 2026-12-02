<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * API : un corps annoncé en JSON mais mal formé (virgule oubliée, guillemet manquant…) est refusé avec un message
 * explicite (400 `INVALID_JSON`), au lieu d'être lu comme vide et de faire croire que tous les champs manquent.
 */
class RejectInvalidJson
{
    public function handle(Request $request, Closure $next): Response
    {
        $body = $request->getContent();

        if ($request->isJson() && trim($body) !== '') {
            json_decode($body);

            if (json_last_error() !== JSON_ERROR_NONE) {
                return response()->json([
                    'message' => 'Corps de la requête : JSON invalide ('.json_last_error_msg().'). Vérifiez les virgules, guillemets et accolades.',
                    'code' => 'INVALID_JSON',
                ], 400);
            }
        }

        return $next($request);
    }
}
