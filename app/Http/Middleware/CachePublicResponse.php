<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * Cache court des lectures publiques du catalogue (événements, points, offres, catégories), identiques pour tous :
 * à l'ouverture des ventes, des milliers de téléphones les rechargent en même temps. La réponse est gardée
 * quelques secondes (CATALOG_CACHE_SECONDS, Redis partagé par les serveurs). Les places restantes affichées
 * peuvent avoir quelques secondes de retard : la commande, elle, revérifie toujours la capacité.
 */
class CachePublicResponse
{
    public function handle(Request $request, Closure $next): Response
    {
        $seconds = (int) config('eventtrans.performance.catalog_cache_seconds');

        if ($seconds <= 0 || ! $request->isMethod('GET')) {
            return $next($request);
        }

        $query = $request->query();
        ksort($query);
        $key = 'public-response:'.sha1($request->path().'?'.http_build_query($query));
        $cached = Cache::get($key);

        if (is_array($cached)) {
            return response((string) $cached['content'], 200, ['Content-Type' => (string) $cached['type'], 'X-Cache' => 'HIT']);
        }

        $response = $next($request);

        // Seules les réponses réussies sont gardées (une erreur ou un 404 n'est jamais servi depuis le cache).
        if ($response->getStatusCode() === 200) {
            Cache::put($key, ['content' => (string) $response->getContent(), 'type' => (string) $response->headers->get('Content-Type', 'application/json')], $seconds);
            $response->headers->set('X-Cache', 'MISS');
        }

        return $response;
    }
}
