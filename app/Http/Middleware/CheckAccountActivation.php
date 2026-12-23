<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class CheckAccountActivation
{
    /**
     * Handle an incoming request.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        // Exclude the deactivated page itself from redirection
        if ($request->routeIs('deactivated')) {
            return $next($request);
        }

        if (Auth::check()) {
            if (!\App\Http\Controllers\Auth\LoginController::hasDashboardAccess(Auth::user())) {
                Auth::logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();
                return redirect()->route('login')->with('error', 'This account does not have access to the admin dashboard.');
            }

            if (Auth::user()->is_active !== 'active') {
                // Redirect to the deactivation page
                return redirect()->route('deactivated');
            }
        }
        return $next($request);
    }
}
