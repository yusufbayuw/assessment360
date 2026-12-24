<?php

namespace App\Http\Controllers;

use App\Models\AuditEntry;
use App\Models\Employee;
use App\Models\EmployeePortalAccount;
use App\Services\Assessment\EmployeePortal;
use App\Services\Assessment\EmployeePortalPolicy;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class EmployeePortalController extends Controller
{
    private const SESSION_VERSION = 'employee_portal.credential_version';

    public function index(Request $request): View|RedirectResponse
    {
        abort_unless(EmployeePortal::available(), 404);
        $account = $this->current($request);
        if (! $account) {
            return view('employee-portal.login');
        }
        if ($account->must_change_password) {
            return view('employee-portal.password');
        }

        return view('employee-portal.index', [
            'results' => EmployeePortal::ownResults($account->employee_id)->with(['period', 'acknowledgement'])->latest('id')->paginate(15),
        ]);
    }

    public function login(Request $request): RedirectResponse
    {
        abort_unless(EmployeePortal::available(), 404);
        $data = $request->validate(['username' => ['required', 'string', 'max:50'], 'password' => ['required', 'string', 'max:72']]);
        $username = trim($data['username']);
        $key = 'employee-login:'.hash('sha256', mb_strtolower($username).'|'.$request->ip());
        $ipKey = 'employee-login-ip:'.hash('sha256', (string) $request->ip());
        if (RateLimiter::tooManyAttempts($key, 5) || RateLimiter::tooManyAttempts($ipKey, 100)) {
            throw ValidationException::withMessages(['username' => 'Percobaan masuk terlalu banyak. Coba beberapa saat lagi.']);
        }
        $account = EmployeePortalAccount::whereHas('employee', fn ($query) => $query->where('employee_number', $username)->where('active', true))->where('active', true)->first();
        $password = $data['password'];
        // Perform comparable password work for unknown or disabled accounts.
        $valid = false;
        if (strlen($password) <= 72) {
            if ($account) {
                $valid = Hash::check($password, $account->password);
            } else {
                Hash::make($password);
            }
        }
        if (! $account || ! $valid || ! EmployeePortal::ownResults($account->employee_id)->exists()) {
            RateLimiter::hit($key, 60);
            RateLimiter::hit($ipKey, 60);
            throw ValidationException::withMessages(['username' => 'Akun atau kata sandi tidak valid. Hubungi SDM jika memerlukan bantuan.']);
        }
        RateLimiter::clear($key);
        Auth::guard('employee_portal')->login($account);
        $request->session()->regenerate(true);
        $request->session()->put(self::SESSION_VERSION, $account->credential_version);
        AuditEntry::record('employee_portal.login', $account, null, ['employee_id' => $account->employee_id]);

        return redirect()->route('employee-portal.home');
    }

    public function changePassword(Request $request): RedirectResponse
    {
        $account = $this->requireAccount($request, false);
        $data = $request->validate(['password' => ['required', 'string', 'confirmed', 'max:72']]);
        EmployeePortal::validatePassword($data['password']);
        $version = DB::transaction(function () use ($account, $data): int {
            $employee = Employee::lockForUpdate()->findOrFail($account->employee_id);
            $fresh = EmployeePortalAccount::lockForUpdate()->findOrFail($account->id);
            abort_unless($employee->active && $fresh->active && $fresh->must_change_password && $fresh->credential_version === $account->credential_version, 403);
            if (Hash::check($data['password'], $fresh->password)) {
                throw ValidationException::withMessages(['password' => 'Gunakan kata sandi baru yang berbeda dari kata sandi sementara.']);
            }
            $fresh->update(['password' => Hash::make($data['password']), 'must_change_password' => false, 'credential_version' => $fresh->credential_version + 1]);
            AuditEntry::record('employee_portal.password_changed', $fresh, null, ['employee_id' => $fresh->employee_id]);

            return $fresh->credential_version;
        }, 3);
        $request->session()->regenerate(true);
        $request->session()->put(self::SESSION_VERSION, $version);

        return redirect()->route('employee-portal.home');
    }

    public function show(Request $request, int $result): View
    {
        $account = $this->requireAccount($request);
        $record = EmployeePortal::ownResults($account->employee_id)->with(['participant', 'period', 'acknowledgement'])->findOrFail($result);

        AuditEntry::record('employee_portal.result_viewed', $record, null, ['employee_id' => $account->employee_id]);

        $replacement = $record->period->replacement_period_id === null ? null : EmployeePortal::ownResults($account->employee_id)
            ->where('assessment_period_id', $record->period->replacement_period_id)->whereHas('period', fn ($period) => $period->released())->first();

        return view('employee-portal.result', ['result' => $record, 'report' => $record->period->isReleased() ? EmployeePortalPolicy::employeeReport($record) : null, 'replacement' => $replacement]);
    }

    public function acknowledge(Request $request, int $result, EmployeePortal $portal): RedirectResponse
    {
        $account = $this->requireAccount($request);
        $portal->acknowledge($account, $result, $request->only(['confirmed', 'response', 'clarification_requested']));

        return redirect()->route('employee-portal.result', $result);
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::guard('employee_portal')->logout();
        $request->session()->forget(self::SESSION_VERSION);
        $request->session()->regenerate(true);

        return redirect()->route('employee-portal.home');
    }

    private function current(Request $request): ?EmployeePortalAccount
    {
        $guard = Auth::guard('employee_portal');
        $id = $guard->id();
        if (! $id) {
            return null;
        }
        $account = EmployeePortalAccount::with('employee')->find($id);
        if ($account?->active && $account->employee->active && $account->credential_version === $request->session()->get(self::SESSION_VERSION)
            && EmployeePortal::ownResults($account->employee_id)->exists()) {
            return $account;
        }
        $guard->logout();
        $request->session()->forget(self::SESSION_VERSION);
        $request->session()->regenerate(true);

        return null;
    }

    private function requireAccount(Request $request, bool $changed = true): EmployeePortalAccount
    {
        abort_unless(EmployeePortal::available(), 404);
        $account = $this->current($request);
        abort_unless($account && (! $changed || ! $account->must_change_password), 403);

        return $account;
    }
}
