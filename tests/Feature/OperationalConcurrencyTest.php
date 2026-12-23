<?php

namespace Tests\Feature;

use App\Enums\AdminRole;
use App\Filament\Pages\Settings;
use App\Models\ApplicationSetting;
use App\Models\AuditEntry;
use App\Models\User;
use App\Services\Assessment\PeriodLifecycle;
use App\Services\Assessment\ReviewerCredentials;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Tests\Support\AssessmentScenario;
use Tests\TestCase;

class OperationalConcurrencyTest extends TestCase
{
    use RefreshDatabase;

    public function test_distinct_reviewers_can_log_in_from_a_shared_ip_within_one_minute(): void
    {
        $this->freezeTime();
        $accounts = $this->issueReviewers(36);
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.10']);

        foreach ($accounts as $entry) {
            $this->post(route('reviewer.login'), [
                'username' => $entry['account']->username,
                'password' => $entry['password'],
            ])->assertRedirect(route('reviewer.home'));
            $this->assertAuthenticatedAs($entry['account'], 'reviewer');
            $this->post(route('reviewer.logout'))->assertRedirect(route('reviewer.home'));
            $this->assertGuest('reviewer');
        }
    }

    public function test_shared_ip_failure_budget_persists_after_success_and_expires(): void
    {
        $this->freezeTime();
        $entry = $this->issueReviewers(1)[0];
        $credentials = ['username' => $entry['account']->username, 'password' => $entry['password']];
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.10']);
        // Different syntactically valid unknown accounts must still share the IP budget.
        $prefixes = str_split('ABCDEFGHJKLMNPQRSTUVWXYZ');
        for ($i = 0; $i < 29; $i++) {
            $username = 'QA-'.str_repeat('A', 6).$prefixes[intdiv($i, count($prefixes))].$prefixes[$i % count($prefixes)];
            $this->postJson(route('reviewer.login'), ['username' => $username, 'password' => 'invalid'])
                ->assertUnprocessable()->assertJsonValidationErrors('username');
        }

        $this->post(route('reviewer.login'), $credentials)->assertRedirect(route('reviewer.home'));
        $this->post(route('reviewer.logout'));
        $this->postJson(route('reviewer.login'), ['username' => 'QA-ZZZZZZZZ', 'password' => 'invalid'])
            ->assertUnprocessable()->assertJsonValidationErrors('username');
        $blocked = $this->postJson(route('reviewer.login'), $credentials)->assertStatus(429);
        $this->assertGreaterThan(0, (int) $blocked->headers->get('Retry-After'));
        $this->assertGuest('reviewer');

        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.11']);
        $this->post(route('reviewer.login'), $credentials)->assertRedirect(route('reviewer.home'));
        $this->post(route('reviewer.logout'));

        $this->travel(61)->seconds();
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.10']);
        $this->post(route('reviewer.login'), $credentials)->assertRedirect(route('reviewer.home'));
        $this->assertAuthenticatedAs($entry['account'], 'reviewer');
    }

    public function test_settings_reject_stale_form_even_when_both_saves_are_in_same_second(): void
    {
        $this->freezeTime();
        $this->signInAdmin();
        ApplicationSetting::create([]);
        $first = Livewire::test(Settings::class);
        $stale = Livewire::test(Settings::class)
            ->fillForm(['organization_address' => 'Alamat draf QA']);

        $first->fillForm(['reviewer_username_prefix' => 'QA360'])->call('save')->assertHasNoFormErrors();
        $stale->call('save');

        $this->assertSame('QA360', ApplicationSetting::current()->reviewer_username_prefix);
        $this->assertNull(ApplicationSetting::current()->organization_address);
        $this->assertSame(1, AuditEntry::where('event', 'settings.updated')->count());
        $stale->assertSet('data.organization_address', 'Alamat draf QA')
            ->assertNotified('Pengaturan telah berubah');

        $first->fillForm(['organization_address' => 'Alamat baru QA'])->call('save')->assertHasNoFormErrors();
        $this->assertSame('Alamat baru QA', ApplicationSetting::current()->organization_address);
        $this->assertSame(2, AuditEntry::where('event', 'settings.updated')->count());

        Livewire::test(Settings::class)
            ->fillForm(['organization_address' => 'Alamat draf QA'])->call('save')->assertHasNoFormErrors();
        $this->assertSame('QA360', ApplicationSetting::current()->reviewer_username_prefix);
        $this->assertSame('Alamat draf QA', ApplicationSetting::current()->organization_address);
    }

    public function test_settings_reject_stale_form_loaded_before_singleton_was_created(): void
    {
        $this->signInAdmin();
        $this->assertDatabaseCount('application_settings', 0);
        $first = Livewire::test(Settings::class);
        $stale = Livewire::test(Settings::class);

        $first->fillForm(['application_name' => 'QA Baru'])->call('save')->assertHasNoFormErrors();
        $stale->fillForm(['application_name' => 'QA Lama'])->call('save');
        $this->assertSame('QA Baru', ApplicationSetting::current()->application_name);
        $this->assertSame(1, AuditEntry::where('event', 'settings.updated')->count());
        $stale->assertNotified('Pengaturan telah berubah');
    }

    public function test_settings_version_cannot_be_overridden_by_the_client(): void
    {
        $this->signInAdmin();
        ApplicationSetting::create([]);
        $this->withoutExceptionHandling();
        $this->expectException(CannotUpdateLockedPropertyException::class);

        Livewire::test(Settings::class)->set('settingsVersion', 'forged');
    }

    private function issueReviewers(int $quantity): array
    {
        $scenario = new AssessmentScenario;
        app(PeriodLifecycle::class)->schedule($scenario->hr, $scenario->period->id);
        app(PeriodLifecycle::class)->advance($scenario->period->id);

        return app(ReviewerCredentials::class)->issue($scenario->hr, $scenario->period->id, [
            'type' => 'external_unidentified', 'quantity' => $quantity,
        ], (string) Str::uuid());
    }

    private function signInAdmin(): void
    {
        $this->actingAs(User::factory()->create(['role' => AdminRole::SuperAdministrator, 'active' => true]), 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }
}
