<?php

namespace App\Support\Api;

use App\Exceptions\TenantViolationException;
use App\Services\Access\PlanLimitExceeded;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * One error shape for every /api response:
 *   { "error": { "code": "validation_failed", "message": "...", "status": 422, "errors": {field: [..]}?, "request_id": "01J..." } }
 * Server errors never leak exception text, paths or SQL.
 */
class ApiErrors
{
    public static function render(Throwable $e, Request $request): ?JsonResponse
    {
        // limiters and other code wrap ready-made responses in HttpResponseException: let those through untouched
        if (! $request->is('api/*') || $e instanceof HttpResponseException) {
            return null;
        }

        $headers = [];
        $errors = null;

        [$status, $code, $message] = match (true) {
            $e instanceof ValidationException => [$e->status, $e->status === 429 ? 'too_many_attempts' : 'validation_failed', 'The given data was invalid.'],
            $e instanceof AuthenticationException => [401, 'unauthenticated', 'Authentication is required.'],
            $e instanceof AuthorizationException => [403, 'forbidden', 'You are not allowed to do that.'],
            $e instanceof ModelNotFoundException => [404, 'not_found', 'Not found.'],
            $e instanceof TenantViolationException => [403, 'tenant_violation', 'You are not allowed to do that.'],
            $e instanceof PlanLimitExceeded => [422, 'plan_limit_exceeded', $e->getMessage()],
            $e instanceof HttpExceptionInterface => [$e->getStatusCode(), self::codeFor($e->getStatusCode()), self::messageFor($e->getStatusCode(), $e->getMessage())],
            default => [500, 'server_error', 'Something went wrong on the server.'],
        };

        if ($e instanceof ValidationException) {
            $errors = $e->errors();
        }

        if ($e instanceof HttpExceptionInterface) {
            $headers = $e->getHeaders();
        }

        if ($status === 500) {
            report($e);
        }

        return response()->json(['error' => array_filter([
            'code' => $code, 'message' => $message, 'status' => $status, 'errors' => $errors, 'request_id' => $request->attributes->get('request_id'),
        ], fn ($v) => $v !== null)], $status, $headers);
    }

    private static function codeFor(int $status): string
    {
        return match ($status) {
            401 => 'unauthenticated', 403 => 'forbidden', 404 => 'not_found', 405 => 'method_not_allowed', 409 => 'conflict', 413 => 'payload_too_large',
            419 => 'csrf_mismatch', 422 => 'validation_failed', 429 => 'too_many_requests', default => $status >= 500 ? 'server_error' : 'http_error',
        };
    }

    private static function messageFor(int $status, string $given): string
    {
        return match ($status) {
            401 => 'Authentication is required.', 403 => 'You are not allowed to do that.', 404 => 'Not found.', 405 => 'Method not allowed.',
            429 => 'Too many requests. Slow down and retry later.', 413 => 'The request is too large.',
            default => $status >= 500 ? 'Something went wrong on the server.' : ($given !== '' ? $given : 'Request failed.'),
        };
    }
}
