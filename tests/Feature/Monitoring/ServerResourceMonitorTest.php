<?php

declare(strict_types=1);

namespace Tests\Feature\Monitoring;

use App\Services\Monitoring\ServerResourceMonitorService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ServerResourceMonitorTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Config::set('services.discord.allow_non_prod', true);
        Config::set('services.discord.channels.server_alerts', 'https://discord.com/api/webhooks/123/test-token');
        Config::set('monitoring.enabled', true);
        Config::set('monitoring.cooldown_minutes', 15);
        Config::set('monitoring.thresholds.cpu', ['warning' => 80, 'critical' => 90]);
        Config::set('monitoring.thresholds.memory', ['warning' => 80, 'critical' => 90]);
        Config::set('monitoring.thresholds.disk', ['warning' => 80, 'critical' => 90]);
    }

    public function test_does_not_send_discord_when_all_metrics_are_normal(): void
    {
        Http::fake();

        $service = app(ServerResourceMonitorService::class);
        $result = $service->checkAndNotify([
            'cpu' => ['percent' => 45.0, 'detail' => '1.80 / 4 cores'],
            'memory' => ['percent' => 60.0, 'detail' => '4.8 GB / 8.0 GB'],
            'disk' => ['percent' => 50.0, 'detail' => '25 GB / 50 GB (/)'],
        ]);

        $this->assertEmpty($result['notifications']);
        Http::assertNothingSent();
    }

    public function test_sends_warning_alert_and_respects_cooldown(): void
    {
        Http::fake(['https://discord.com/*' => Http::response(['ok' => true], 200)]);

        $service = app(ServerResourceMonitorService::class);
        $highCpu = [
            'cpu' => ['percent' => 83.5, 'detail' => '3.34 / 4 cores'],
            'memory' => ['percent' => 50.0, 'detail' => '4.0 GB / 8.0 GB'],
            'disk' => ['percent' => 40.0, 'detail' => '20 GB / 50 GB (/)'],
        ];

        $first = $service->checkAndNotify($highCpu);
        $this->assertCount(1, $first['notifications']);
        $this->assertSame('warning', $first['notifications'][0]['level']);
        $this->assertTrue($first['notifications'][0]['sent']);

        // Second check within cooldown should not send another alert
        $second = $service->checkAndNotify($highCpu);
        $this->assertEmpty($second['notifications']);
        Http::assertSentCount(1);

        // After cooldown expires, it should send again
        $this->travel(16)->minutes();
        $third = $service->checkAndNotify($highCpu);
        $this->assertCount(1, $third['notifications']);
        Http::assertSentCount(2);
    }

    public function test_escalates_immediately_from_warning_to_critical_and_sends_recovered(): void
    {
        Http::fake(['https://discord.com/*' => Http::response(['ok' => true], 200)]);

        $service = app(ServerResourceMonitorService::class);

        // 1. Trigger warning
        $service->checkAndNotify([
            'cpu' => ['percent' => 82.0, 'detail' => '3.28 / 4 cores'],
            'memory' => ['percent' => 40.0, 'detail' => '3.2 GB / 8.0 GB'],
            'disk' => ['percent' => 40.0, 'detail' => '20 GB / 50 GB (/)'],
        ]);

        // 2. Escalate to critical immediately (inside cooldown window)
        $escalated = $service->checkAndNotify([
            'cpu' => ['percent' => 94.0, 'detail' => '3.76 / 4 cores'],
            'memory' => ['percent' => 40.0, 'detail' => '3.2 GB / 8.0 GB'],
            'disk' => ['percent' => 40.0, 'detail' => '20 GB / 50 GB (/)'],
        ]);

        $this->assertCount(1, $escalated['notifications']);
        $this->assertSame('escalated', $escalated['notifications'][0]['event']);
        $this->assertSame('critical', $escalated['notifications'][0]['level']);

        // 3. Recover back to normal
        $recovered = $service->checkAndNotify([
            'cpu' => ['percent' => 35.0, 'detail' => '1.40 / 4 cores'],
            'memory' => ['percent' => 40.0, 'detail' => '3.2 GB / 8.0 GB'],
            'disk' => ['percent' => 40.0, 'detail' => '20 GB / 50 GB (/)'],
        ]);

        $this->assertCount(1, $recovered['notifications']);
        $this->assertSame('recovered', $recovered['notifications'][0]['event']);
        $this->assertSame('normal', $recovered['notifications'][0]['level']);

        Http::assertSentCount(3);
    }

    public function test_monitor_command_runs_dry_run_successfully(): void
    {
        Http::fake();

        $this->artisan('server:monitor-resources --dry-run')
            ->assertExitCode(0);

        Http::assertNothingSent();
    }
}
