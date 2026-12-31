<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Baseline browser protections for every response.
 *
 * Pages may only be framed by the application itself, which stops another site
 * from loading settings or destructive actions in a hidden frame. The hosted
 * subscribe form is the exception: its embed code is an iframe on the owner's
 * own site. A response that already sets one of these headers keeps its own:
 * the hosted email copy, for instance, sends frame-ancestors 'none'.
 */
class AddSecurityHeaders
{
    /**
     * Pages built to be embedded on customer sites with an iframe.
     *
     * @var list<string>
     */
    private const array EMBEDDABLE_ROUTES = [
        'public.subscribe_forms.show',
    ];

    /**
     * Not a script policy: the pages rely on inline bootstrapping that one
     * would need nonces for. These directives only close what no page uses, a
     * <base> that redirects relative URLs and plugin content.
     */
    private const string CONTENT_SECURITY_POLICY = "base-uri 'self'; object-src 'none'";

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $this->setMissing($response, 'X-Content-Type-Options', 'nosniff');
        $this->setMissing($response, 'Referrer-Policy', 'strict-origin-when-cross-origin');

        if ($request->isSecure()) {
            $this->setMissing($response, 'Strict-Transport-Security', 'max-age=31536000');
        }

        $this->setMissing($response, 'Content-Security-Policy', self::CONTENT_SECURITY_POLICY);

        if ($request->routeIs(...self::EMBEDDABLE_ROUTES)) {
            return $response;
        }

        $this->setMissing($response, 'X-Frame-Options', 'SAMEORIGIN');

        // Added as a header of its own rather than merged into an existing
        // policy: browsers enforce every policy they receive, so it can only
        // narrow one.
        if (! $this->declaresFrameAncestors($response)) {
            $response->headers->set('Content-Security-Policy', "frame-ancestors 'self'", false);
        }

        return $response;
    }

    private function setMissing(Response $response, string $name, string $value): void
    {
        if (! $response->headers->has($name)) {
            $response->headers->set($name, $value);
        }
    }

    private function declaresFrameAncestors(Response $response): bool
    {
        foreach ($response->headers->all('Content-Security-Policy') as $policy) {
            if (is_string($policy) && stripos($policy, 'frame-ancestors') !== false) {
                return true;
            }
        }

        return false;
    }
}
