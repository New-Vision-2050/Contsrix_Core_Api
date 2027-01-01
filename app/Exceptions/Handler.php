<?php

namespace App\Exceptions;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Exceptions\UnauthorizedException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

class Handler
{
    /**
     * Never put the stack trace in a response: it holds file paths and call arguments.
     * The full exception is still reported to the log and to Sentry.
     */
    public static function handle(Throwable $e): JsonResponse
    {
        return match (true) {
            $e instanceof ValidationException => response()->json([
                'success' => false,
                'message' => __('validation.validation_failed'),
                'errors' => $e->errors(),
            ], 422),

            $e instanceof AuthenticationException => response()->json([
                'success' => false,
                'message' => __('validation.unauthenticated'),
            ], 401),

            $e instanceof AuthorizationException,
            $e instanceof AccessDeniedHttpException => response()->json([
                'success' => false,
                'message' => __('validation.unauthorized'),
            ], 403),
            $e instanceof UnauthorizedException => response()->json([
                'success' => false,
                'message' => __('validation.unauthorized'),
                'error' => $e->getMessage(),
            ], 404),

            $e instanceof NotFoundHttpException => response()->json([
                'success' => false,
                'message' => __('validation.resource_not_found'),
                'error' => $e->getMessage(),
            ], 404),

            $e instanceof HttpException => response()->json([
                'success' => false,
                'message' => $e->getMessage() ?: 'HTTP Error',
                'error' => $e->getMessage(),
            ], $e->getStatusCode()),

            $e instanceof CustomException => response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], $e->getStatusCode()),

            default => response()->json([
                'success' => false,
                'message' => 'Something went wrong, please try again later.',
                'error' => $e->getMessage(),
            ], 500),
        };
    }
}
