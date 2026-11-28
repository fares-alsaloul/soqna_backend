<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sets the request locale from Accept-Language (D-88: ar and en; default ar).
 * Adding fr or tr later only needs the code here and its lang folder.
 */
class SetLocaleFromHeader
{
    /** @var list<string> */
    public const SUPPORTED = ['ar', 'en'];

    public const DEFAULT = 'ar';

    public function handle(Request $request, Closure $next): Response
    {
        $locale = $request->getPreferredLanguage(self::SUPPORTED) ?? self::DEFAULT;

        // getPreferredLanguage() returns the first supported locale when the header is missing.
        if (! $request->headers->has('Accept-Language')) {
            $locale = self::DEFAULT;
        }

        app()->setLocale($locale);

        $response = $next($request);
        $response->headers->set('Content-Language', $locale);

        return $response;
    }
}
