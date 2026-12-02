<?php

namespace App\Http\Middleware;

use App\Models\ApplicationSetting;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AssessmentLocale
{
    public function handle(Request $request, Closure $next): Response
    {
        app()->setLocale(ApplicationSetting::current()->locale);

        return $next($request);
    }
}
