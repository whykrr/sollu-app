<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

class PwaServiceWorkerTest extends TestCase
{
    public function test_serves_service_worker_from_root_scope_with_no_cache_headers_and_rewritten_build_paths(): void
    {
        $swPath = public_path('build/sw.js');

        if (! File::exists($swPath)) {
            $this->markTestSkipped('public/build/sw.js has not been built.');
        }

        $response = $this->get('/sw.js');

        $response->assertOk();
        $this->assertStringContainsString('application/javascript', (string) $response->headers->get('Content-Type'));
        $this->assertSame('/', $response->headers->get('Service-Worker-Allowed'));

        $cacheControl = (string) $response->headers->get('Cache-Control');
        $this->assertStringContainsString('no-cache', $cacheControl);
        $this->assertStringContainsString('no-store', $cacheControl);
        $this->assertStringContainsString('must-revalidate', $cacheControl);

        $content = (string) $response->getContent();
        $this->assertStringContainsString('"/build/workbox-', $content);
        $this->assertStringContainsString('url:"/build/assets/', $content);
        $this->assertStringNotContainsString('"./workbox-', $content);
        $this->assertStringNotContainsString('url:"assets/', $content);
    }
}
