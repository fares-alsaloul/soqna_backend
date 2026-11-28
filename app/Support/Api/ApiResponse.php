<?php

namespace App\Support\Api;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\Resources\Json\ResourceCollection;

/**
 * The unified response envelope (docs/architecture/02-backend.md §7).
 *
 * Success:  {success: true, message, data}            (+ meta, links when paginated)
 * Error:    {success: false, message, errors, code}
 */
final class ApiResponse
{
    public static function success(mixed $data = null, ?string $message = null, int $status = 200): JsonResponse
    {
        $payload = [
            'success' => true,
            'message' => $message ?? __('messages.ok'),
        ];

        if ($data instanceof ResourceCollection && $data->resource instanceof LengthAwarePaginator) {
            return self::paginated($data, $message, $status);
        }

        if ($data instanceof JsonResource) {
            $data = $data->resolve(request());
        }

        $payload['data'] = $data;

        return response()->json($payload, $status);
    }

    public static function paginated(ResourceCollection $collection, ?string $message = null, int $status = 200): JsonResponse
    {
        /** @var LengthAwarePaginator<int, mixed> $paginator */
        $paginator = $collection->resource;

        return response()->json([
            'success' => true,
            'message' => $message ?? __('messages.ok'),
            'data' => $collection->resolve(request()),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
            'links' => [
                'first' => $paginator->url(1),
                'last' => $paginator->url($paginator->lastPage()),
                'prev' => $paginator->previousPageUrl(),
                'next' => $paginator->nextPageUrl(),
            ],
        ], $status);
    }

    /**
     * @param  array<string, mixed>  $errors
     */
    public static function error(string $code, string $message, int $status, array $errors = []): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => $message,
            'errors' => (object) $errors,
            'code' => $code,
        ], $status);
    }

    /**
     * @param  array<string, mixed>  $errors
     * @param  array<string, mixed>  $replace
     */
    public static function errorFromCode(ErrorCode $code, array $errors = [], array $replace = []): JsonResponse
    {
        return self::error($code->value, __($code->translationKey(), $replace), $code->status(), $errors);
    }
}
