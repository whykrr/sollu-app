<?php

namespace App\Exceptions;

use App\Constants\AuthorizationMessage;
use App\Constants\ErrorMessage;
use App\Constants\FlashDataVariable;
use App\Jobs\SendDiscordErrorAlertJob;
use App\Logging\Processors\LogTraceContextProcessor;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Sentry\Laravel\Integration;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

class ExceptionHandler
{
    /**
     * Configure application exception handling.
     */
    public function __invoke(Exceptions $exceptions): void
    {
        $this->configureJsonRendering($exceptions);
        $this->configureReporting($exceptions);
        $this->registerRenderers($exceptions);
    }

    /**
     * Determine when exceptions should render as JSON.
     */
    protected function configureJsonRendering(Exceptions $exceptions): void
    {
        $exceptions->shouldRenderJsonWhen(fn (Request $request, Throwable $e) => $this->shouldRenderJson($request));
    }

    /**
     * Configure exception reporting and logging.
     */
    protected function configureReporting(Exceptions $exceptions): void
    {
        Integration::handles($exceptions);

        $exceptions->report(function (Throwable $e) {
            $traceId = LogTraceContextProcessor::getTraceId();

            Log::error($e->getMessage(), [
                'trace_id' => $traceId,
                'exception' => $e::class,
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'trace' => $e->getTraceAsString(),
            ]);

            if ($this->shouldAlertDiscord($e)) {
                $user = Auth::user();
                $route = app()->runningInConsole()
                    ? implode(' ', $_SERVER['argv'] ?? ['cli'])
                    : (request()->route()?->getName() ?: request()->path());

                SendDiscordErrorAlertJob::dispatchDeduplicated(
                    fingerprint: $e::class.'|'.$e->getFile().':'.$e->getLine(),
                    title: '🚨 Server Error: '.class_basename($e),
                    message: $e->getMessage() ?: 'Unhandled server exception',
                    context: [
                        'trace_id' => $traceId,
                        'environment' => app()->environment(),
                        'route' => $route,
                        'user_id' => $user?->id,
                        'business_id' => $user?->business_id ?? null,
                        'outlet_id' => $user?->outlet_id ?? null,
                        'location' => $e->getFile().':'.$e->getLine(),
                        'stack_trace' => $e->getTraceAsString(),
                    ],
                );
            }
        });
    }

    /**
     * Register renderable exception callbacks.
     */
    protected function registerRenderers(Exceptions $exceptions): void
    {
        // CSRF Token Mismatch / Expired Form
        $exceptions->render(function (TokenMismatchException|HttpException $e, Request $request) {
            if ($e instanceof TokenMismatchException || ($e instanceof HttpException && $e->getStatusCode() === 419)) {
                $request->session()->regenerateToken();

                if ($this->shouldRenderJson($request) || $request->header('X-Inertia')) {
                    $cookie = cookie(
                        'XSRF-TOKEN',
                        $request->session()->token(),
                        (int) config('session.lifetime', 120),
                        '/',
                        config('session.domain'),
                        config('session.secure'),
                        false,
                        false,
                        config('session.same_site', 'lax')
                    );

                    return response()->json([
                        'message' => 'Sesi formulir telah diperbarui.',
                        'csrf_token' => $request->session()->token(),
                        'authenticated' => $request->user() !== null,
                    ], 419)->withCookie($cookie);
                }

                return redirect()->back()->withInput($request->input())->with(FlashDataVariable::FAILED->value, 'Sesi formulir telah kedaluwarsa. Silakan coba kirim kembali.');
            }
        });

        // Authorization & Access Denied
        $exceptions->render(function (AccessDeniedHttpException|AuthorizationException $e, Request $request) {
            if (! $this->isProduction() && ! app()->environment('testing')) {
                return null;
            }

            $message = $e->getMessage();
            if (empty($message) || $message === 'This action is unauthorized.') {
                $message = AuthorizationMessage::CANT_ACCESS_PAGE;
            }

            if ($this->shouldRenderJson($request)) {
                return response()->json(['message' => $message], Response::HTTP_FORBIDDEN);
            }

            return redirect()->back()->with(FlashDataVariable::FAILED->value, $message);
        });

        // Database Error
        $exceptions->render(function (QueryException $e, Request $request) {
            if (! $this->isProduction()) {
                return null;
            }

            if ($this->shouldRenderJson($request)) {
                return response()->json([
                    'message' => ErrorMessage::DATABASE_ERROR,
                    'trace_id' => LogTraceContextProcessor::getTraceId(),
                ], Response::HTTP_INTERNAL_SERVER_ERROR);
            }

            // Prevent infinite redirect loop if GET request fails on the current page
            $previousUrl = url()->previous();
            $currentUrl = $request->fullUrl();

            if ($request->isMethod('GET') && ($previousUrl === $currentUrl || ! $request->hasHeader('referer'))) {
                return null;
            }

            return redirect()->back()->with(FlashDataVariable::FAILED->value, ErrorMessage::DATABASE_ERROR);
        });

        // Model / Data Not Found
        $exceptions->render(function (ModelNotFoundException $e, Request $request) {
            if (! $this->isProduction()) {
                return null;
            }

            if ($this->shouldRenderJson($request)) {
                return response()->json(['message' => ErrorMessage::DATA_NOT_FOUND], Response::HTTP_NOT_FOUND);
            }

            return redirect()->back()->with(FlashDataVariable::FAILED->value, ErrorMessage::DATA_NOT_FOUND);
        });

        // Route / Page Not Found
        $exceptions->render(function (NotFoundHttpException $e, Request $request) {
            if (! $this->isProduction()) {
                return null;
            }

            $isModelNotFound = $e->getPrevious() instanceof ModelNotFoundException;
            $message = $isModelNotFound ? ErrorMessage::DATA_NOT_FOUND : ErrorMessage::PAGE_NOT_FOUND;

            if ($this->shouldRenderJson($request)) {
                return response()->json(['message' => $message], Response::HTTP_NOT_FOUND);
            }

            return redirect()->back()->with(FlashDataVariable::FAILED->value, $message);
        });

        // Throttle / Rate Limiting
        $exceptions->render(function (ThrottleRequestsException $e, Request $request) {
            if ($request->is('login') || $request->is('register') || $request->is('forgot') || $request->is('reset-password')) {
                throw ValidationException::withMessages([
                    'email' => ErrorMessage::TOO_MANY_REQUESTS,
                ]);
            }

            if (! $this->isProduction()) {
                return null;
            }

            if ($this->shouldRenderJson($request)) {
                return response()->json(['message' => ErrorMessage::TOO_MANY_REQUESTS], Response::HTTP_TOO_MANY_REQUESTS);
            }

            return redirect()->back()->with(FlashDataVariable::FAILED->value, ErrorMessage::TOO_MANY_REQUESTS);
        });

        // Business Logic & Domain / Argument Exceptions
        $exceptions->render(function (InvalidArgumentException|DomainException $e, Request $request) {
            $message = $e->getMessage();

            if ($this->shouldRenderJson($request)) {
                return response()->json(['message' => $message], Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            return redirect()->back()->withInput($request->input())->with(FlashDataVariable::FAILED->value, $message);
        });

        // HTTP Client / Business Errors (400 Bad Request, 422 Unprocessable, etc.)
        $exceptions->render(function (HttpException $e, Request $request) {
            if (! $this->isProduction() && ! app()->environment('testing')) {
                return null;
            }

            $statusCode = $e->getStatusCode();
            if (in_array($statusCode, [419, 403, 404], true)) {
                return null;
            }

            if ($this->shouldRenderJson($request)) {
                return response()->json(['message' => $e->getMessage()], $statusCode);
            }

            if (in_array($statusCode, [400, 422], true)) {
                return redirect()->back()->with(FlashDataVariable::FAILED->value, $e->getMessage());
            }
        });

        // Fallback Server Error (500) for JSON APIs in production with trace_id
        $exceptions->render(function (Throwable $e, Request $request) {
            if (! $this->isProduction()) {
                return null;
            }

            if ($e instanceof ValidationException || $e instanceof AuthenticationException) {
                return null;
            }

            if ($this->shouldRenderJson($request)) {
                return response()->json([
                    'message' => 'Terjadi kesalahan pada server. Silakan hubungi tim dukungan dengan kode referensi berikut.',
                    'trace_id' => LogTraceContextProcessor::getTraceId(),
                ], Response::HTTP_INTERNAL_SERVER_ERROR);
            }

            return null;
        });
    }

    /**
     * Determine whether an exception warrants a critical Discord alert.
     */
    protected function shouldAlertDiscord(Throwable $e): bool
    {
        if (! $this->isProduction() && ! config('services.discord.allow_non_prod', false)) {
            return false;
        }

        if ($e instanceof ValidationException
            || $e instanceof AuthenticationException
            || $e instanceof AuthorizationException
            || $e instanceof AccessDeniedHttpException
            || $e instanceof ModelNotFoundException
            || $e instanceof NotFoundHttpException
            || $e instanceof TokenMismatchException
            || $e instanceof ThrottleRequestsException
            || $e instanceof DomainException
            || $e instanceof InvalidArgumentException) {
            return false;
        }

        if ($e instanceof HttpException && $e->getStatusCode() < 500) {
            return false;
        }

        return true;
    }

    /**
     * Check whether the incoming request expects a JSON response.
     */
    protected function shouldRenderJson(Request $request): bool
    {
        return $request->expectsJson() || $request->is('api/*') || $request->getHost() === config('domain.api');
    }

    /**
     * Check whether the application is running in production.
     */
    protected function isProduction(): bool
    {
        return app()->isProduction();
    }
}
