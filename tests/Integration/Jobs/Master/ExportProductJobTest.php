<?php

namespace Tests\Integration\Jobs\Master;

use App\Jobs\Master\ExportProductJob;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExportProductJobTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_returns_correct_module_name(): void
    {
        $user = new User;
        $user->id = '00000000-0000-0000-0000-000000000001';
        $job = new ExportProductJob($user, '00000000-0000-0000-0000-000000000002');

        $this->assertEquals('Produk', $job->getModuleName());
    }

    public function test_it_generates_valid_filename_pattern(): void
    {
        $user = new User;
        $user->id = '00000000-0000-0000-0000-000000000001';
        $job = new ExportProductJob($user, '00000000-0000-0000-0000-000000000002');

        $fileName = $job->getFileName();

        $this->assertStringStartsWith('produk_export_', $fileName);
        $this->assertStringEndsWith('.xlsx', $fileName);
    }

    public function test_it_uses_updated_headers_aligned_with_import_template(): void
    {
        $user = new User;
        $user->id = '00000000-0000-0000-0000-000000000001';
        $job = new ExportProductJob($user, '00000000-0000-0000-0000-000000000002');

        $headers = $job->getHeaders();

        $this->assertNotContains('Tipe Produk', $headers);
        $this->assertNotContains('Harga Dasar', $headers);
        $this->assertContains('Harga Jual', $headers);
        $this->assertContains('Stok Awal', $headers);
        $this->assertContains('Harga Beli', $headers);
    }

    public function test_it_uses_service_headers_and_metadata_when_filtered_to_service(): void
    {
        $user = new User;
        $user->id = '00000000-0000-0000-0000-000000000001';
        $job = new ExportProductJob($user, '00000000-0000-0000-0000-000000000002', ['product_type' => 'service']);

        $headers = $job->getHeaders();

        $this->assertEquals('Produk Layanan', $job->getModuleName());
        $this->assertStringStartsWith('produk_layanan_export_', $job->getFileName());
        $this->assertEquals([
            'Kode Layanan',
            'Barcode',
            'Nama Layanan',
            'Kategori',
            'Deskripsi',
            'Tarif Layanan',
            'Status Tampil',
        ], $headers);
    }
}
