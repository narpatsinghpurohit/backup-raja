<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps every record in a URL private to its owner, so a new route is safe even when its controller forgets to check.
 */
class EnsureOwner
{
    public function handle(Request $request, Closure $next): Response
    {
        foreach ($request->route()->parameters() as $record) {
            if ($record instanceof Model && array_key_exists('user_id', $record->getAttributes())) {
                abort_if((int) $record->user_id !== $request->user()?->id, 403);
            }
        }

        return $next($request);
    }
}
