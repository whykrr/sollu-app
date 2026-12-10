<?php

namespace App\Http\Middleware;

use App\Logging\Processors\LogTraceContextProcessor;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AttachTraceId
{
    /**
     * Propagate or generate a request trace ID and attach it to the response.
     */
    public function handle(Request $request, Closure $next): Response
    {
        LogTraceContextProcessor::resetTraceId();

        $incomingTraceId = trim((string) $request->header('X-Trace-Id', ''));
        if ($incomingTraceId !== '' && strlen($incomingTraceId) <= 64 && preg_match('/^[A-Za-z0-9\-_.:]+$/', $incomingTraceId)) {
            LogTraceContextProcessor::setTraceId($incomingTraceId);
        }

        $traceId = LogTraceContextProcessor::getTraceId();

        $response = $next($request);
        $response->headers->set('X-Trace-Id', $traceId);

        return $response;
    }
}
