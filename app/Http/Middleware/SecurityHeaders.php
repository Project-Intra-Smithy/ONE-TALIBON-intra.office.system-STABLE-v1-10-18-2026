<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class SecurityHeaders
{
    private static ?string $cachedBootstrapHash = null;

    public function handle(Request $request, Closure $next): Response
    {
        /** @var Response $response */
        $response = $next($request);

        if (! $response->headers->has('X-Content-Type-Options')) {
            $response->headers->set('X-Content-Type-Options', 'nosniff');
        }
        if (! $response->headers->has('X-Frame-Options')) {
            $response->headers->set('X-Frame-Options', 'SAMEORIGIN');
        }
        if (! $response->headers->has('Referrer-Policy')) {
            $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        }
        if (! $response->headers->has('Content-Security-Policy')) {
            $response->headers->set('Content-Security-Policy', $this->contentSecurityPolicy());
        }

        return $response;
    }

    public static function appearanceBootstrapScriptHash(): string
    {
        if (self::$cachedBootstrapHash !== null) {
            return self::$cachedBootstrapHash;
        }

        $template = @file_get_contents(resource_path('views/app.blade.php'));
        if (! is_string($template) || ! preg_match('/<script>([\s\S]*?)<\/script>/', $template, $matches)) {
            return '';
        }

        self::$cachedBootstrapHash = "'sha256-".base64_encode(hash('sha256', $matches[1], true))."'";

        return self::$cachedBootstrapHash;
    }

    private function contentSecurityPolicy(): string
    {
        $scriptSources = ["'self'"];
        $bootstrapHash = self::appearanceBootstrapScriptHash();
        if ($bootstrapHash !== '') {
            $scriptSources[] = $bootstrapHash;
        }

        $styleSources = ["'self'", "'unsafe-inline'"];
        $connectSources = ["'self'"];

        // Allow local Vite HMR only when running a local dev server with public/hot.
        if (app()->environment('local') && is_file(public_path('hot'))) {
            $hot = trim((string) @file_get_contents(public_path('hot')));
            if ($hot !== '' && preg_match('#^https?://[a-zA-Z0-9.:-]+$#', $hot) === 1) {
                $wsOrigin = preg_replace('/^http/', 'ws', $hot);
                $scriptSources[] = $hot;
                $scriptSources[] = "'unsafe-inline'";
                $styleSources[] = $hot;
                $connectSources[] = $hot;
                if (is_string($wsOrigin)) {
                    $connectSources[] = $wsOrigin;
                }
            }
        }

        return implode('; ', [
            "default-src 'self'",
            "base-uri 'self'",
            "form-action 'self'",
            "frame-ancestors 'self'",
            "object-src 'none'",
            'script-src '.implode(' ', $scriptSources),
            'style-src '.implode(' ', $styleSources),
            "img-src 'self' data: blob:",
            "font-src 'self' data:",
            'connect-src '.implode(' ', $connectSources),
            "frame-src 'self' blob:",
            "worker-src 'self' blob:",
        ]);
    }
}
