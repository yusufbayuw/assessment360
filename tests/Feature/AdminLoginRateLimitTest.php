<?php

namespace Tests\Feature;

use App\Enums\AdminRole;
use App\Filament\Auth\Login;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Livewire\Livewire;
use Tests\TestCase;

class AdminLoginRateLimitTest extends TestCase
{
    use RefreshDatabase;

    private const string PASSWORD = 'Synthetic-admin-login-2026';

    public function test_ten_distinct_active_administrators_can_authenticate_from_one_ip(): void
    {
        $this->freezeTime();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $users = User::factory()->count(10)->create(['active' => true, 'role' => AdminRole::HumanResources, 'password' => self::PASSWORD]);

        foreach ($users as $user) {
            $this->login($user->email)->assertHasNoFormErrors()->assertRedirect();
            $this->assertAuthenticatedAs($user, 'web');
            Auth::guard('web')->logout();
        }
    }

    public function test_five_failed_password_checks_block_the_ip_even_after_a_success(): void
    {
        $this->freezeTime();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $valid = User::factory()->create(['active' => true, 'role' => AdminRole::HumanResources, 'password' => self::PASSWORD]);
        $disabled = User::factory()->create(['active' => false, 'role' => AdminRole::HumanResources, 'password' => self::PASSWORD]);

        // Unknown, wrong-password and disabled accounts retain native generic errors.
        $this->login('unknown@example.test')->assertHasFormErrors(['email']);
        $this->login($valid->email, 'invalid')->assertHasFormErrors(['email']);
        $this->login($disabled->email)->assertHasFormErrors(['email']);
        $this->login('another-unknown@example.test')->assertHasFormErrors(['email']);
        $this->assertGuest('web');

        $this->login($valid->email)->assertRedirect();
        $this->assertAuthenticatedAs($valid, 'web');
        Auth::guard('web')->logout();

        $this->login('fifth-failure@example.test')->assertHasFormErrors(['email']);
        $this->login($valid->email)->assertNotified();
        $this->assertGuest('web');

        // A client-supplied forwarded IP must not bypass the limiter.
        Livewire::withHeaders(['X-Forwarded-For' => '192.0.2.10']);
        $this->login($valid->email)->assertNotified();
        $this->assertGuest('web');

        $this->travel(61)->seconds();
        $this->login($valid->email)->assertRedirect();
        $this->assertAuthenticatedAs($valid, 'web');
    }

    public function test_repeated_account_attempts_and_total_requests_are_bounded(): void
    {
        $this->freezeTime();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $user = User::factory()->create(['active' => true, 'role' => AdminRole::HumanResources, 'password' => self::PASSWORD]);

        for ($i = 0; $i < 5; $i++) {
            $this->login($user->email)->assertRedirect();
            Auth::guard('web')->logout();
        }
        $this->login(strtoupper($user->email))->assertNotified();
        $this->assertGuest('web');

        // Another ten eligible accounts fit the bounded fifteen-request window.
        $users = User::factory()->count(11)->create(['active' => true, 'role' => AdminRole::HumanResources, 'password' => self::PASSWORD]);
        foreach ($users->take(10) as $other) {
            $this->login($other->email)->assertRedirect();
            Auth::guard('web')->logout();
        }
        $this->login($users->last()->email)->assertNotified();
        $this->assertGuest('web');
        $this->travel(61)->seconds();
        $this->login($users->last()->email)->assertRedirect();
    }

    private function login(string $email, string $password = self::PASSWORD)
    {
        return Livewire::test(Login::class)->fillForm(['email' => $email, 'password' => $password])->call('authenticate');
    }
}
