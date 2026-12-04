<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnableBrowserDiagnostics
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethod('GET')) {
            if ($request->query('eruda') === '1') {
                $request->session()->put('browser_diagnostics', true);
            } elseif ($request->query('eruda') === '0') {
                $request->session()->forget('browser_diagnostics');
            }
        }

        $response = $next($request);
        if (!$request->isMethod('GET') || !$request->session()->get('browser_diagnostics')
            || !$response->isSuccessful()
            || !str_starts_with((string) $response->headers->get('Content-Type'), 'text/html')) {
            return $response;
        }

        $html = $response->getContent();
        $body = is_string($html) ? strripos($html, '</body>') : false;
        if ($body !== false) {
            $snippet = '<script src="https://cdn.jsdelivr.net/npm/eruda"></script><script>if (window.eruda) eruda.init();</script>';
            $response->setContent(substr_replace($html, $snippet, $body, 0));
            $response->headers->remove('Content-Length');
            $response->headers->remove('ETag');
            $response->headers->set('Cache-Control', 'private, no-store');
        }

        return $response;
    }
}
