<?php

namespace App\Http\Controllers;

use App\Enums\AssignmentStatus;
use App\Enums\PeriodStatus;
use App\Http\Middleware\ReviewerSession;
use App\Models\ApplicationSetting;
use App\Models\AssessmentAssignment;
use App\Models\ReviewerAccount;
use App\Services\Assessment\InstrumentDefinition;
use App\Services\Assessment\ReviewerSubmissions;
use App\Services\Assessment\ReviewerUsername;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

class ReviewerPortalController
{
    public function index(Request $request): View
    {
        $reviewer = ReviewerSession::current($request);
        if ($reviewer === null) {
            return view('reviewer.login', ['settings' => ApplicationSetting::current()]);
        }

        $assignments = $reviewer->assignments()->with(['participant', 'period'])->orderBy('id')->get();
        $completed = $assignments->where('status', AssignmentStatus::Completed)->count();
        $status = $request->query('status', 'all');
        $status = is_string($status) && in_array($status, ['all', 'incomplete', 'completed'], true) ? $status : 'all';
        $search = $request->query('q', '');
        $search = is_string($search) ? mb_substr(trim($search), 0, 120) : '';
        $visible = $assignments->filter(fn (AssessmentAssignment $assignment): bool => match ($status) {
            'incomplete' => $assignment->status !== AssignmentStatus::Completed,
            'completed' => $assignment->status === AssignmentStatus::Completed,
            default => true,
        })->filter(fn (AssessmentAssignment $assignment): bool => $search === '' || str_contains(
            mb_strtolower($assignment->participant->identity_snapshot['name'].' '.$assignment->participant->identity_snapshot['unit']),
            mb_strtolower($search),
        ))->sortBy(fn (AssessmentAssignment $assignment): int => match ($assignment->status) {
            AssignmentStatus::Draft => 0, AssignmentStatus::Pending => 1, AssignmentStatus::Completed => 2,
        });
        $next = $assignments->firstWhere('status', AssignmentStatus::Draft) ?? $assignments->firstWhere('status', AssignmentStatus::Pending);

        return view('reviewer.dashboard', [
            'period' => $reviewer->period, 'assignments' => $visible, 'total' => $assignments->count(), 'completed' => $completed,
            'deadline' => $reviewer->effectiveDeadline(), 'next' => $next, 'filterStatus' => $status, 'search' => $search,
            'settings' => ApplicationSetting::current(),
        ]);
    }

    public function login(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'username' => ['required', 'string', 'max:'.ReviewerUsername::MAX_LENGTH, 'regex:'.ReviewerUsername::LOGIN_PATTERN],
            'password' => ['required', 'string', 'max:72'],
        ]);
        $username = strtoupper($data['username']);
        $ipKey = 'reviewer:ip:'.hash('sha256', (string) $request->ip());
        $credentialKey = 'reviewer:account:'.hash('sha256', $username.'|'.$request->ip());
        if (RateLimiter::tooManyAttempts($ipKey, 30) || RateLimiter::tooManyAttempts($credentialKey, 5)) {
            $seconds = max(RateLimiter::availableIn($ipKey), RateLimiter::availableIn($credentialKey), 1);
            abort(429, 'Terlalu banyak percobaan. Tunggu sebentar sebelum mencoba lagi.', ['Retry-After' => (string) $seconds]);
        }
        RateLimiter::hit($credentialKey, 60);

        $reviewer = ReviewerAccount::with('period')->where('username', $username)->first();
        $matches = false;
        if ($reviewer === null) {
            Hash::make($data['password']);
        } else {
            $matches = Hash::check($data['password'], $reviewer->password);
        }
        if (! $matches || $reviewer === null || ! $reviewer->usable()
            || ! in_array($reviewer->period->status, [PeriodStatus::Scheduled, PeriodStatus::Open, PeriodStatus::Closed], true)) {
            // A shared network's budget is for failed logins, not successful reviewers.
            RateLimiter::hit($ipKey, 60);
            throw ValidationException::withMessages(['username' => 'Nama pengguna atau kata sandi tidak dapat digunakan.']);
        }

        Auth::guard('reviewer')->login($reviewer);
        $request->session()->regenerate(true);
        $request->session()->put(ReviewerSession::CREDENTIAL_VERSION, $reviewer->credential_version);
        RateLimiter::clear($credentialKey);

        return redirect()->route('reviewer.home');
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::guard('reviewer')->logout();
        $request->session()->forget(ReviewerSession::CREDENTIAL_VERSION);
        $request->session()->regenerate(true);

        return redirect()->route('reviewer.home');
    }

    public function edit(Request $request, int $assignment): View
    {
        $record = $this->assignment($request, $assignment);
        if ($record->status === AssignmentStatus::Completed) {
            return $this->completedView($record);
        }
        abort_unless($record->period->acceptsResponses(), 423, 'Periode pengisian sedang tidak terbuka.');

        return view('reviewer.form', ['assignment' => $record, 'answers' => $record->draft?->answers ?? [], 'settings' => ApplicationSetting::current(), 'deadline' => Auth::guard('reviewer')->user()->effectiveDeadline()]);
    }

    public function autosave(Request $request, int $assignment, ReviewerSubmissions $submissions): JsonResponse
    {
        $data = $this->draftInput($request);
        $revision = $submissions->saveDraft(Auth::guard('reviewer')->user(), $assignment, $data['revision'], $data['answers']);

        return response()->json(['revision' => $revision]);
    }

    public function prepareReview(Request $request, int $assignment, ReviewerSubmissions $submissions): RedirectResponse
    {
        $data = $this->draftInput($request);
        $submissions->saveDraft(Auth::guard('reviewer')->user(), $assignment, $data['revision'], $data['answers'], review: true);

        return redirect()->route('reviewer.review', $assignment);
    }

    public function review(Request $request, int $assignment): View|RedirectResponse
    {
        $record = $this->assignment($request, $assignment);
        if ($record->status === AssignmentStatus::Completed) {
            return $this->completedView($record);
        }
        abort_unless($record->period->acceptsResponses() && $record->draft !== null, 423, 'Simpan draf di periode pengisian terlebih dahulu.');

        if ($record->reviewed_revision !== $record->revision) {
            return redirect()->route('reviewer.assignment', $record);
        }

        return view('reviewer.review', ['assignment' => $record, 'answers' => $record->draft->answers, 'deadline' => Auth::guard('reviewer')->user()->effectiveDeadline(), 'settings' => ApplicationSetting::current()]);
    }

    public function submit(Request $request, int $assignment, ReviewerSubmissions $submissions): RedirectResponse
    {
        $data = $request->validate(['revision' => ['required', 'integer', 'min:0'], 'confirm' => ['accepted']]);
        $submissions->submit(Auth::guard('reviewer')->user(), $assignment, $data['revision']);

        return redirect()->route('reviewer.assignment', $assignment);
    }

    private function completedView(AssessmentAssignment $record): View
    {
        $reviewer = Auth::guard('reviewer')->user();
        $next = $reviewer->period->acceptsResponses()
            ? ($reviewer->assignments()->where('status', AssignmentStatus::Draft->value)->orderBy('id')->first()
                ?? $reviewer->assignments()->where('status', AssignmentStatus::Pending->value)->orderBy('id')->first())
            : null;

        return view('reviewer.completed', ['assignment' => $record, 'next' => $next]);
    }

    private function assignment(Request $request, int $id): AssessmentAssignment
    {
        $reviewer = ReviewerSession::current($request);
        $record = $reviewer->assignments()->with(['participant', 'period', 'version'])->findOrFail($id);
        Gate::forUser($reviewer)->authorize('answer', $record);

        return $record;
    }

    private function draftInput(Request $request): array
    {
        $data = $request->validate([
            'revision' => ['required', 'integer', 'min:0'],
            'answers' => ['sometimes', 'array', 'max:200'],
            'answers_na' => ['sometimes', 'array', 'max:200'],
            'answers_na.*' => ['accepted'],
        ]);
        $answers = $data['answers'] ?? [];
        foreach (array_keys($data['answers_na'] ?? []) as $code) {
            $answers[$code] = InstrumentDefinition::NOT_APPLICABLE;
        }

        return ['revision' => (int) $data['revision'], 'answers' => $answers];
    }
}
