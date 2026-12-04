<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RestrictEmployerPortal
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->role === User::ROLE_EMPLOYER) {
            if ($request->routeIs('login')) {
                return redirect()->route('employer-portal.dashboard');
            }
            abort_unless($request->routeIs('employer-portal.*', 'logout', 'portal'), 403);
        }

        return $next($request);
    }
}
