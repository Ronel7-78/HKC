<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureMetricsAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = (string) config('metrics.token');
        $provided = (string) $request->bearerToken();

        // Un 404 ne révèle pas qu'un endpoint de supervision existe.
        if (! config('metrics.enabled') || blank($token) || ! hash_equals($token, $provided)) {
            abort(404);
        }

        return $next($request);
    }
}
