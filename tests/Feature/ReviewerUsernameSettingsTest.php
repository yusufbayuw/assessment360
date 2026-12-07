<?php

namespace Tests\Feature;

use App\Enums\AdminRole;
use App\Filament\Pages\IssueReviewerAccounts;
use App\Filament\Pages\Settings;
use App\Models\ApplicationSetting;
use App\Models\AuditEntry;
use App\Models\ReviewerAccount;
use App\Models\User;
use App\Services\Assessment\PeriodLifecycle;
use App\Services\Assessment\ReviewerCredentials;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\AssessmentScenario;
use Tests\TestCase;

class ReviewerUsernameSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_settings_preview_normalizes_prefix_and_audits_changes(): void
    {
        $admin = User::factory()->create(['role' => AdminRole::SuperAdministrator, 'active' => true]);
        $this->actingAs($admin, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->assertSame('RV', ApplicationSetting::current()->reviewer_username_prefix);

        $component = Livewire::test(Settings::class)
            ->assertSee('Akun Penilai')
            ->assertSee('RV-K7M4X9AB')
            ->fillForm(['reviewer_username_prefix' => 'ytb360'])
            ->assertSee('YTB360-K7M4X9AB')
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('YTB360', ApplicationSetting::current()->reviewer_username_prefix);
        $audit = AuditEntry::where('event', 'settings.updated')->latest('id')->firstOrFail();
        $this->assertSame($admin->id, $audit->actor_id);
        $this->assertSame([
            'reviewer_username_prefix_before' => 'RV',
            'reviewer_username_prefix_after' => 'YTB360',
        ], $audit->context);

        foreach (['', 'TOOLONG8', 'RV-X', 'A B', 'Å', '<RV>'] as $invalid) {
            $component->fillForm(['reviewer_username_prefix' => $invalid])
                ->call('save')->assertHasFormErrors(['reviewer_username_prefix']);
            $this->assertSame('YTB360', ApplicationSetting::current()->reviewer_username_prefix);
        }

        $component->fillForm(['reviewer_username_prefix' => 'A123456'])->call('save')->assertHasNoFormErrors();
        $this->assertSame('A123456', ApplicationSetting::current()->reviewer_username_prefix);

        $hr = User::factory()->create(['role' => AdminRole::HumanResources, 'active' => true]);
        $this->actingAs($hr, 'web')->get(Settings::getUrl(panel: 'admin'))->assertForbidden();
        $this->assertSame('A123456', ApplicationSetting::current()->reviewer_username_prefix);
    }

    public function test_prefix_changes_only_new_accounts_and_all_historical_prefixes_can_log_in(): void
    {
        $s = new AssessmentScenario;
        app(PeriodLifecycle::class)->schedule($s->hr, $s->period->id);
        app(PeriodLifecycle::class)->advance($s->period->id);
        $credentials = app(ReviewerCredentials::class);
        $issue = fn (int $quantity): array => $credentials->issue($s->hr, $s->period->id, [
            'type' => 'external_unidentified', 'quantity' => $quantity,
        ], (string) Str::uuid());
        $legacy = $issue(1)[0];
        $this->assertMatchesRegularExpression('/^RV-[A-HJ-NP-Z2-9]{8}$/', $legacy['account']->username);

        ApplicationSetting::updateOrCreate(['id' => 1], ['reviewer_username_prefix' => 'YTB']);
        $this->actingAs($s->hr, 'web')->get(IssueReviewerAccounts::getUrl(panel: 'admin'))->assertOk()->assertSee('YTB-XXXXXXXX');
        $new = $issue(2);
        foreach ($new as $entry) {
            $this->assertMatchesRegularExpression('/^YTB-[A-HJ-NP-Z2-9]{8}$/', $entry['account']->username);
            $this->assertTrue(Hash::check($entry['password'], $entry['account']->fresh()->password));
        }
        $this->assertNotSame($new[0]['account']->username, $new[1]['account']->username);

        ApplicationSetting::updateOrCreate(['id' => 1], ['reviewer_username_prefix' => 'A123456']);
        $latest = $issue(1)[0];
        $this->assertMatchesRegularExpression('/^A123456-[A-HJ-NP-Z2-9]{8}$/', $latest['account']->username);
        $this->assertSame(16, strlen($latest['account']->username));
        $this->assertSame($legacy['account']->username, $legacy['account']->fresh()->username);
        $this->assertSame($new[0]['account']->username, $new[0]['account']->fresh()->username);

        Auth::guard('web')->logout();
        $this->get('/')->assertOk()->assertSee('A123456-XXXXXXXX');
        foreach ([$legacy, ...$new, $latest] as $entry) {
            $this->post(route('reviewer.login'), [
                'username' => strtolower($entry['account']->username), 'password' => $entry['password'],
            ])->assertRedirect(route('reviewer.home'));
            $this->assertAuthenticatedAs($entry['account'], 'reviewer');
            $this->post(route('reviewer.logout'))->assertRedirect(route('reviewer.home'));
            $this->assertGuest('reviewer');
        }

        $reset = $credentials->reset($s->hr, $legacy['account']);
        $this->assertSame($legacy['account']->username, $reset['account']->username);
        $this->assertSame(2, $reset['account']->credential_version);
        $this->assertFalse(Hash::check($legacy['password'], $reset['account']->password));
        $this->post(route('reviewer.login'), ['username' => $reset['account']->username, 'password' => $reset['password']])
            ->assertRedirect(route('reviewer.home'));
        $this->assertAuthenticatedAs($reset['account'], 'reviewer');

        $this->assertDatabaseCount('reviewer_accounts', 4);
        $this->assertSame(4, ReviewerAccount::distinct()->count('username'));
    }

    public function test_login_keeps_strict_suffix_and_prefix_format(): void
    {
        foreach (['-ABCDEFGH', '12345678-ABCDEFGH', 'RV-A BCDEFG', 'RV-ABCDEFGHI', 'RV-ABCDOFGH', 'RV-ABCD1FGH', 'A-B-ABCDEFGH'] as $invalid) {
            $this->postJson(route('reviewer.login'), ['username' => $invalid, 'password' => 'SyntheticInvalid'])
                ->assertUnprocessable()->assertJsonValidationErrors('username');
            $this->assertGuest('reviewer');
        }
    }
}
