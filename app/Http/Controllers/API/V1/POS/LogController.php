<?php

namespace App\Http\Controllers\API\V1\POS;

use App\Http\Controllers\Controller;
use App\Jobs\SendDiscordErrorAlertJob;
use App\Logging\Processors\LogTraceContextProcessor;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class LogController extends Controller
{
    /**
     * Handle incoming error logs from POS devices.
     */
    public function error(Request $request)
    {
        $request->validate([
            'error' => 'required|string',
            'stack_trace' => 'nullable|string',
            'device_info' => 'nullable|array',
            'app_version' => 'nullable|string',
            'trace_id' => 'nullable|string|max:64',
        ]);

        $traceId = $request->input('trace_id') ?: LogTraceContextProcessor::getTraceId();
        $device = $request->user(); // Assuming authenticated via sanctum (pos.device middleware)

        Log::error('POS Client Error: '.$request->input('error'), [
            'trace_id' => $traceId,
            'device_id' => $device?->id,
            'device_name' => $device?->name,
            'app_version' => $request->input('app_version', 'Unknown'),
        ]);

        if (config('app.env') !== 'production' && ! config('services.discord.allow_non_prod', false)) {
            return response()->json([
                'message' => 'Logs are only forwarded to Discord in production.',
                'trace_id' => $traceId,
            ], 200);
        }

        if (! config('services.discord.webhook_url')) {
            Log::warning('Discord Webhook URL is not configured.');

            return response()->json([
                'message' => 'Discord Webhook URL is not configured.',
                'trace_id' => $traceId,
            ], 500);
        }

        $fingerprint = 'pos|'.($device?->id ?? 'unknown').'|'.substr($request->input('error'), 0, 120);

        SendDiscordErrorAlertJob::dispatchDeduplicated(
            fingerprint: $fingerprint,
            title: '🚨 POS Client Error',
            message: $request->input('error'),
            context: [
                'trace_id' => $traceId,
                'environment' => app()->environment(),
                'device' => $device ? "{$device->id} / {$device->name}" : 'Unknown',
                'app_version' => $request->input('app_version', 'Unknown'),
                'stack_trace' => $request->input('stack_trace'),
                'device_info' => $request->input('device_info'),
            ],
        );

        return response()->json([
            'message' => 'Error logged successfully.',
            'trace_id' => $traceId,
        ], 200);
    }
}
