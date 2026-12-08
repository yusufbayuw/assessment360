<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class ExperienceErrorPagesTest extends TestCase
{
    public function test_service_errors_do_not_depend_on_database_session_or_assets(): void
    {
        config(['app.debug' => false]);
        foreach ([
            403 => 'Akses tidak tersedia',
            404 => 'Halaman tidak ditemukan',
            409 => 'Data telah berubah',
            419 => 'Sesi telah berakhir',
            423 => 'Pengisian belum tersedia',
            429 => 'Terlalu banyak percobaan',
            500 => 'Layanan mengalami kendala',
            503 => 'Layanan sementara tidak tersedia',
        ] as $code => $title) {
            Route::get('/admin/demo-error-'.$code, fn () => abort($code, 'SENSITIVE-SYNTHETIC-DETAIL'));
            $response = $this->get('/admin/demo-error-'.$code)->assertStatus($code)->assertSee($title)
                ->assertSee('Kembali ke panel administrasi')->assertDontSee('SENSITIVE-SYNTHETIC-DETAIL')
                ->assertDontSee('Vite manifest');
            $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
            $this->getJson('/admin/demo-error-'.$code)->assertStatus($code)->assertJsonStructure(['message']);
        }
    }
}
