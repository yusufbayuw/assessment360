<?php

namespace App\Http\Middleware;

use App\Enums\PeriodStatus;
use App\Models\ReviewerAccount;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class ReviewerSession
{
    public const CREDENTIAL_VERSION = 'reviewer.credential_version';

    public function handle(Request $request, Closure $next): Response
    {
        if (self::current($request) === null) {
            if ($request->expectsJson()) {
                abort(401);
            }

            return redirect()->route('reviewer.home');
        }

        return $next($request);
    }

    public static function current(Request $request): ?ReviewerAccount
    {
        $guard = Auth::guard('reviewer');
        $account = $guard->user();
        if ($account === null) {
            return null;
        }
        if ($account->credential_version === $request->session()->get(self::CREDENTIAL_VERSION) && $account->usable()
            && in_array($account->period->status, [PeriodStatus::Scheduled, PeriodStatus::Open, PeriodStatus::Closed], true)) {
            return $account;
        }

        $guard->logout();
        $request->session()->forget(self::CREDENTIAL_VERSION);
        $request->session()->regenerate(true);

        return null;
    }
}
