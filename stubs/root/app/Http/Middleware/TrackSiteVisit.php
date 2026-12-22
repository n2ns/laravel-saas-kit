<?php

namespace App\Http\Middleware;

use App\Services\SiteAnalyticsTracker;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class TrackSiteVisit
{
    public function __construct(
        private readonly SiteAnalyticsTracker $tracker,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        // terminate() also runs when an earlier middleware answered, such as a redirect to login.
        $request->attributes->set('track_site_visit', true);

        return $next($request);
    }

    /**
     * Runs after the response is sent, so tracking does not delay the page.
     */
    public function terminate(Request $request, Response $response): void
    {
        if ($request->attributes->get('track_site_visit') && $this->tracker->shouldTrackVisit($request, $response->getStatusCode())) {
            $this->tracker->trackVisit($request);
        }
    }
}
