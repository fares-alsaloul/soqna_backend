<?php

use App\Http\Middleware\AssignRequestId;
use App\Http\Middleware\SetLocaleFromHeader;
use App\Support\Api\ApiException;
use App\Support\Api\ApiResponse;
use App\Support\Api\ErrorCode;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Validation\ValidationException;
use Modules\Auth\Http\Middleware\EnsurePermission;
use Modules\Auth\Http\Middleware\EnsureStaff;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Global, so even unmatched routes (404) get a request ID and a translated message.
        $middleware->prepend([AssignRequestId::class, SetLocaleFromHeader::class]);

        // Sanctum SPA cookies for the admin panel (D-41); mobile uses bearer tokens.
        // Forwarded headers only from the proxies in config/trustedproxy.php (none by default): the client IP and
        // scheme, never the host or port.
        $middleware->trustProxies(headers: Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO);

        $middleware->statefulApi();
        $middleware->throttleApi('api');

        // P26: check staff and role permission before route-model binding, so a role without the permission gets
        // 403 whether the id exists or not (a 404 would tell it which ids exist).
        $middleware->prependToPriorityList(before: SubstituteBindings::class, prepend: EnsureStaff::class);
        $middleware->prependToPriorityList(before: SubstituteBindings::class, prepend: EnsurePermission::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $isApi = fn (Request $request): bool => $request->is('api/*') || $request->expectsJson();

        $exceptions->shouldRenderJsonWhen($isApi);

        // Never echo request input that may contain secrets into the error log.
        $exceptions->dontFlash(['password', 'password_confirmation', 'current_password', 'otp', 'code', 'token']);

        $exceptions->render(function (Throwable $e, Request $request) use ($isApi) {
            if (! $isApi($request)) {
                return null;
            }

            return match (true) {
                $e instanceof ApiException => ApiResponse::error(
                    $e->errorCode,
                    __($e->translationKey, $e->replace),
                    $e->status,
                    $e->errors,
                )->withHeaders($e->retryAfter === null ? [] : ['Retry-After' => $e->retryAfter]),
                $e instanceof ValidationException => ApiResponse::errorFromCode(ErrorCode::ValidationFailed, $e->errors()),
                $e instanceof AuthenticationException => ApiResponse::errorFromCode(ErrorCode::Unauthenticated),
                $e instanceof AuthorizationException,
                $e instanceof AccessDeniedHttpException => ApiResponse::errorFromCode(ErrorCode::Forbidden),
                $e instanceof ModelNotFoundException,
                $e instanceof NotFoundHttpException => ApiResponse::errorFromCode(ErrorCode::NotFound),
                $e instanceof ThrottleRequestsException,
                $e instanceof TooManyRequestsHttpException => ApiResponse::errorFromCode(ErrorCode::TooManyRequests)
                    ->withHeaders($e->getHeaders()),
                // Other 4xx (405, 413, …) have no code in error-codes.md yet: proposed change request, see P06 report.
                $e instanceof HttpExceptionInterface && $e->getStatusCode() < 500 => ApiResponse::error(
                    'HTTP_'.$e->getStatusCode(),
                    __('errors.request_failed'),
                    $e->getStatusCode(),
                ),
                // Unexpected errors: generic message, no exception details or stack trace, in every environment.
                default => ApiResponse::errorFromCode(ErrorCode::ServerError),
            };
        });
    })->create();
