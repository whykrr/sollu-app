<?php

namespace App\Support\Logging;

use App\Logging\Processors\LogTraceContextProcessor;
use Illuminate\Support\Facades\Auth;
use Sentry\Event;
use Sentry\EventHint;

class SentryBeforeSend
{
    /**
     * Scrub sensitive PII/secrets and attach safe tenant/trace context before sending to Sentry.
     */
    public static function handle(Event $event, ?EventHint $hint = null): ?Event
    {
        $event->setTag('trace_id', LogTraceContextProcessor::getTraceId());

        $user = Auth::user();
        if ($user) {
            if (isset($user->business_id)) {
                $event->setTag('business_id', (string) $user->business_id);
            }
            if (isset($user->outlet_id)) {
                $event->setTag('outlet_id', (string) $user->outlet_id);
            }
            if (isset($user->id)) {
                $event->setTag('user_id', (string) $user->id);
            }
        }

        $request = $event->getRequest();
        if (is_array($request)) {
            $event->setRequest(SensitiveDataScrubber::scrubArray($request));
        }

        $extra = $event->getExtra();
        if (! empty($extra)) {
            $event->setExtra(SensitiveDataScrubber::scrubArray($extra));
        }

        return $event;
    }
}
