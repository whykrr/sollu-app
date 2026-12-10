<?php

namespace Tests\Feature;

use App\Jobs\SendDiscordErrorAlertJob;
use App\Logging\Processors\LogTraceContextProcessor;
use App\Support\Logging\SensitiveDataScrubber;
use App\Support\Logging\SentryBeforeSend;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Sentry\Event;
use Tests\TestCase;

class ErrorTrackingStandardTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        LogTraceContextProcessor::resetTraceId();
    }

    public function test_attach_trace_id_middleware_propagates_incoming_trace_id(): void
    {
        $response = $this->withHeaders([
            'X-Trace-Id' => 'pos-trace-12345',
        ])->get('/up');

        $response->assertHeader('X-Trace-Id', 'pos-trace-12345');
    }

    public function test_attach_trace_id_middleware_generates_uuid_when_absent(): void
    {
        $response = $this->get('/up');

        $traceId = $response->headers->get('X-Trace-Id');
        $this->assertNotEmpty($traceId);
        $this->assertMatchesRegularExpression('/^[0-9a-f\-]{36}$/i', (string) $traceId);
    }

    public function test_sensitive_data_scrubber_redacts_secrets_recursively(): void
    {
        $scrubbed = SensitiveDataScrubber::scrubArray([
            'trace_id' => 'abc-123',
            'business_id' => 42,
            'password' => 'secret123',
            'nested' => [
                'pin' => '123456',
                'authorization' => 'Bearer xyz',
                'server_key' => 'Mid-server-xxx',
                'safe_field' => 'ok',
            ],
        ]);

        $this->assertSame('abc-123', $scrubbed['trace_id']);
        $this->assertSame(42, $scrubbed['business_id']);
        $this->assertSame('[REDACTED]', $scrubbed['password']);
        $this->assertSame('[REDACTED]', $scrubbed['nested']['pin']);
        $this->assertSame('[REDACTED]', $scrubbed['nested']['authorization']);
        $this->assertSame('[REDACTED]', $scrubbed['nested']['server_key']);
        $this->assertSame('ok', $scrubbed['nested']['safe_field']);
    }

    public function test_sentry_before_send_attaches_trace_id_and_scrubs_request(): void
    {
        LogTraceContextProcessor::setTraceId('sentry-trace-999');

        $event = Event::createEvent();
        $event->setRequest([
            'headers' => ['authorization' => 'Bearer secret-token', 'accept' => 'application/json'],
            'data' => ['pin' => '9999', 'outlet_id' => 7],
        ]);

        $processed = SentryBeforeSend::handle($event);

        $this->assertNotNull($processed);
        $this->assertSame('sentry-trace-999', $processed->getTags()['trace_id'] ?? null);
        $this->assertSame('[REDACTED]', $processed->getRequest()['headers']['authorization']);
        $this->assertSame('application/json', $processed->getRequest()['headers']['accept']);
        $this->assertSame('[REDACTED]', $processed->getRequest()['data']['pin']);
        $this->assertSame(7, $processed->getRequest()['data']['outlet_id']);
    }

    public function test_discord_error_alert_job_deduplicates_within_cooldown(): void
    {
        Queue::fake();
        Cache::flush();
        config(['services.discord.allow_non_prod' => true]);

        $first = SendDiscordErrorAlertJob::dispatchDeduplicated(
            fingerprint: 'RuntimeException|Test.php:10',
            title: 'Test Error',
            message: 'Something broke',
            context: ['trace_id' => 't-1', 'password' => 'should-redact'],
            cooldownSeconds: 300,
        );

        $second = SendDiscordErrorAlertJob::dispatchDeduplicated(
            fingerprint: 'RuntimeException|Test.php:10',
            title: 'Test Error',
            message: 'Something broke',
            context: ['trace_id' => 't-2'],
            cooldownSeconds: 300,
        );

        $this->assertTrue($first);
        $this->assertFalse($second);
        Queue::assertPushed(SendDiscordErrorAlertJob::class, 1);
    }

    public function test_500_error_view_renders_trace_id_reference_code(): void
    {
        LogTraceContextProcessor::setTraceId('view-trace-500');

        $html = view('errors.500')->render();

        $this->assertStringContainsString('Kode Referensi Error', $html);
        $this->assertStringContainsString('view-trace-500', $html);
    }
}
