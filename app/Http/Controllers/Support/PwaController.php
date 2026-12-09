<?php

declare(strict_types=1);

namespace App\Http\Controllers\Support;

use App\Http\Controllers\Controller;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\File;

class PwaController extends Controller
{
    /**
     * Serve the built service worker from root scope with strict no-cache headers
     * so Android WebAPKs and iOS standalone PWAs reliably detect new deployments.
     */
    public function serviceWorker(): Response
    {
        $swPath = public_path('build/sw.js');

        if (! File::exists($swPath)) {
            return response('Service worker not built yet.', 404, [
                'Content-Type' => 'text/plain; charset=utf-8',
                'Cache-Control' => 'no-cache, no-store, must-revalidate, max-age=0',
            ]);
        }

        $content = File::get($swPath);

        // Rewrite relative /build/ asset & workbox chunk paths so /sw.js works from root '/'
        $content = str_replace(
            [
                '"./workbox-',
                'url:"assets/',
                'url:"manifest.webmanifest"',
            ],
            [
                '"/build/workbox-',
                'url:"/build/assets/',
                'url:"/build/manifest.webmanifest"',
            ],
            $content
        );

        return response($content, 200, [
            'Content-Type' => 'application/javascript; charset=utf-8',
            'Service-Worker-Allowed' => '/',
            'Cache-Control' => 'no-cache, no-store, must-revalidate, max-age=0',
            'Pragma' => 'no-cache',
            'Expires' => '0',
        ]);
    }
}
