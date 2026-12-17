<?php

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException as ThrottleRequestsException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        //
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        $exceptions->render(function (Throwable $e, Request $request) {
            if (! ($request->is('api/*') || $request->expectsJson())) {
                return null;
            }

            [$status, $code, $details] = match (true) {
                $e instanceof ValidationException => [422, 'validation_failed', $e->errors()],
                $e instanceof AuthenticationException => [401, 'unauthenticated', null],
                $e instanceof AuthorizationException => [403, 'forbidden', null],
                $e instanceof ModelNotFoundException, $e instanceof NotFoundHttpException => [404, 'not_found', null],
                $e instanceof ThrottleRequestsException => [429, 'too_many_requests', null],
                $e instanceof HttpExceptionInterface => [$e->getStatusCode(), 'http_error', null],
                default => [500, 'server_error', null],
            };

            return response()->json([
                'error' => [
                    'code' => $code,
                    'message' => $status === 500 && ! config('app.debug') ? 'Server error.' : ($e->getMessage() ?: $code),
                    'details' => $details,
                ],
            ], $status);
        });
    })->create();
