<?php

namespace Tests\Feature;

use App\Enums\AdminRole;
use App\Filament\Pages\Settings;
use App\Models\ApplicationSetting;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class WhiteLabelBrandingTest extends TestCase
{
    use RefreshDatabase;

    public function test_default_branding_and_optional_organization(): void
    {
        $this->assertSame('', ApplicationSetting::current()->organization_name);
        $this->get('/')->assertOk()->assertSee('Assessment360')->assertDontSee('<small></small>', false);

        ApplicationSetting::create(['organization_name' => 'Custom Organization', 'application_name' => 'Custom App', 'primary_color' => '#123456']);
        $this->get('/')->assertOk()->assertSee('Custom App')->assertSee('Custom Organization');

        $admin = User::factory()->create(['role' => AdminRole::SuperAdministrator, 'active' => true]);
        $this->actingAs($admin, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::test(Settings::class)->fillForm(['organization_name' => null])->call('save')->assertHasNoFormErrors();
        $settings = ApplicationSetting::current();
        $this->assertSame('', $settings->organization_name);
        $this->assertSame('Custom App', $settings->application_name);
        $this->assertSame('#123456', $settings->primary_color);
        $this->get('/')->assertOk()->assertSee('Custom App')->assertDontSee('Custom Organization')->assertDontSee('<small></small>', false);
    }

    public function test_report_uses_application_name_without_an_organization(): void
    {
        $render = fn (): string => view('documents.assessment-report', [
            'settings' => ApplicationSetting::current(), 'title' => 'Laporan Contoh', 'headers' => ['Nama'], 'rows' => [],
        ])->render();

        $this->assertStringContainsString('<strong>Assessment360</strong>', $render());
        ApplicationSetting::create(['organization_name' => 'Custom Organization']);
        $this->assertStringContainsString('<strong>Custom Organization</strong>', $render());
    }
}
