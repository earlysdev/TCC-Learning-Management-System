<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class LogActivity
{
    /**
     * Pass requests through without dumping raw API paths or system configuration endpoints
     * into activity_logs. Meaningful user interactions are explicitly logged with clean
     * titles and descriptions by their owning controllers via ActivityLog::record().
     */
    public function handle(Request $request, Closure $next): Response
    {
        return $next($request);
    }
}
