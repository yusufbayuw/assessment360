<?php

use App\Http\Middleware\AssessmentResponseHeaders;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->append(AssessmentResponseHeaders::class);
        $middleware->redirectGuestsTo(fn (): string => route('filament.admin.auth.login'));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash(['answers', 'answers_na', 'recipient_name', 'password', 'password_confirmation', 'response', 'resolution']);
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
        $exceptions->render(function (ValidationException $exception, Request $request): ?RedirectResponse {
            if ($request->expectsJson()) {
                return null;
            }

            $destination = match ($request->route()?->getName()) {
                'reviewer.login' => 'reviewer.home',
                'employee-portal.login', 'employee-portal.password' => 'employee-portal.home',
                'employee-portal.acknowledge' => 'employee-portal.result',
                'reviewer.autosave', 'reviewer.prepare-review' => 'reviewer.assignment',
                'reviewer.submit' => 'reviewer.review',
                default => null,
            };

            if ($destination === null) {
                return null;
            }

            $redirect = redirect()->route($destination, $request->route()->parameters())
                ->withErrors($exception->errors(), $exception->errorBag);

            if ($destination === 'employee-portal.result') {
                // Restore only explicit checkbox choices on the same result; never flash response text or credentials.
                $redirect->withInput([
                    'employee_result_id' => (string) $request->route('result'),
                    'confirmed' => in_array($request->input('confirmed'), [1, '1', true], true),
                    'clarification_requested' => in_array($request->input('clarification_requested'), [1, '1', true], true),
                ]);
            }

            return $redirect;
        });
    })->create();
