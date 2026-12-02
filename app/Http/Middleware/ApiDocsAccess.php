<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Restricts the developer API documentation page to the emails listed in
 * config('api_docs.allowed_emails').
 */
class ApiDocsAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        $allowed = config('api_docs.allowed_emails', []);

        if (!$user || !in_array(strtolower(trim((string) $user->email)), $allowed, true)) {
            abort(403, 'You are not authorized to view the API documentation.');
        }

        return $next($request);
    }
}
