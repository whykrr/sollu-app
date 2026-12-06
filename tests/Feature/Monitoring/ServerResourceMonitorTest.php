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
        Config::set('monitoring.sustained_minutes', 5);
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

    public function test_ignores_transient_spike_that_drops_before_five_minutes(): void
    {
        Http::fake();

        $service = app(ServerResourceMonitorService::class);
        $highCpu = [
            'cpu' => ['percent' => 88.0, 'detail' => '3.52 / 4 cores'],
            'memory' => ['percent' => 40.0, 'detail' => '3.2 GB / 8.0 GB'],
            'disk' => ['percent' => 40.0, 'detail' => '20 GB / 50 GB (/)'],
        ];
        $normalCpu = [
            'cpu' => ['percent' => 40.0, 'detail' => '1.60 / 4 cores'],
            'memory' => ['percent' => 40.0, 'detail' => '3.2 GB / 8.0 GB'],
            'disk' => ['percent' => 40.0, 'detail' => '20 GB / 50 GB (/)'],
        ];

        // Minute 0: spike starts -> should NOT notify yet
        $start = $service->checkAndNotify($highCpu);
        $this->assertEmpty($start['notifications']);

        // Minute 4: still high, under 5 minutes -> should NOT notify yet
        $this->travel(4)->minutes();
        $minute4 = $service->checkAndNotify($highCpu);
        $this->assertEmpty($minute4['notifications']);

        // Drops back to normal before 5 minutes -> NO alert and NO recovered notification
        $this->travel(30)->seconds();
        $dropped = $service->checkAndNotify($normalCpu);
        $this->assertEmpty($dropped['notifications']);

        Http::assertNothingSent();
    }

    public function test_sends_warning_alert_after_five_minutes_and_respects_cooldown(): void
    {
        Http::fake(['https://discord.com/*' => Http::response(['ok' => true], 200)]);

        $service = app(ServerResourceMonitorService::class);
        $highCpu = [
            'cpu' => ['percent' => 83.5, 'detail' => '3.34 / 4 cores'],
            'memory' => ['percent' => 50.0, 'detail' => '4.0 GB / 8.0 GB'],
            'disk' => ['percent' => 40.0, 'detail' => '20 GB / 50 GB (/)'],
        ];

        // Minute 0: spike starts
        $initial = $service->checkAndNotify($highCpu);
        $this->assertEmpty($initial['notifications']);
        Http::assertNothingSent();

        // Minute 5: sustained for 5 minutes -> sends warning alert
        $this->travel(5)->minutes();
        $sustained = $service->checkAndNotify($highCpu);
        $this->assertCount(1, $sustained['notifications']);
        $this->assertSame('warning', $sustained['notifications'][0]['level']);
        $this->assertTrue($sustained['notifications'][0]['sent']);
        Http::assertSentCount(1);

        // Within 15-minute cooldown -> should NOT send again
        $this->travel(5)->minutes();
        $withinCooldown = $service->checkAndNotify($highCpu);
        $this->assertEmpty($withinCooldown['notifications']);
        Http::assertSentCount(1);

        // After 15-minute cooldown expires -> sends reminder alert
        $this->travel(11)->minutes();
        $afterCooldown = $service->checkAndNotify($highCpu);
        $this->assertCount(1, $afterCooldown['notifications']);
        Http::assertSentCount(2);
    }

    public function test_escalates_immediately_from_warning_to_critical_and_sends_recovered(): void
    {
        Http::fake(['https://discord.com/*' => Http::response(['ok' => true], 200)]);

        $service = app(ServerResourceMonitorService::class);

        // Minute 0: start warning
        $service->checkAndNotify([
            'cpu' => ['percent' => 82.0, 'detail' => '3.28 / 4 cores'],
            'memory' => ['percent' => 40.0, 'detail' => '3.2 GB / 8.0 GB'],
            'disk' => ['percent' => 40.0, 'detail' => '20 GB / 50 GB (/)'],
        ]);

        // Minute 5: sustained warning sent
        $this->travel(5)->minutes();
        $service->checkAndNotify([
            'cpu' => ['percent' => 82.0, 'detail' => '3.28 / 4 cores'],
            'memory' => ['percent' => 40.0, 'detail' => '3.2 GB / 8.0 GB'],
            'disk' => ['percent' => 40.0, 'detail' => '20 GB / 50 GB (/)'],
        ]);

        // Minute 6: escalate to critical immediately (inside cooldown window)
        $this->travel(1)->minutes();
        $escalated = $service->checkAndNotify([
            'cpu' => ['percent' => 94.0, 'detail' => '3.76 / 4 cores'],
            'memory' => ['percent' => 40.0, 'detail' => '3.2 GB / 8.0 GB'],
            'disk' => ['percent' => 40.0, 'detail' => '20 GB / 50 GB (/)'],
        ]);

        $this->assertCount(1, $escalated['notifications']);
        $this->assertSame('escalated', $escalated['notifications'][0]['event']);
        $this->assertSame('critical', $escalated['notifications'][0]['level']);

        // Recover back to normal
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

    public function test_skips_notifications_when_monitoring_is_disabled(): void
    {
        Http::fake();
        Config::set('monitoring.enabled', false);

        $service = app(ServerResourceMonitorService::class);
        $result = $service->checkAndNotify([
            'cpu' => ['percent' => 95.0, 'detail' => '1.90 / 2 cores'],
            'memory' => ['percent' => 92.0, 'detail' => '1.84 GB / 2.00 GB'],
            'disk' => ['percent' => 85.0, 'detail' => '17 GB / 20 GB (/)'],
        ]);

        $this->assertEmpty($result['notifications']);
        Http::assertNothingSent();
    }
}
