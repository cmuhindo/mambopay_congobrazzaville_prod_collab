<?php

namespace App\Http\Responses;

use Illuminate\Http\JsonResponse;

/**
 * Envelope for Stage 34 Web customer auth: {success, data, message, meta}.
 *
 * Errors also carry the stable `code` (and `errors` for validation) that the
 * existing API convention exposes at the top level.
 */
final class WebCustomerAuthResponse
{
    public static function success(mixed $data, string $message, int $status = 200, ?array $meta = null): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $data,
            'message' => $message,
            'meta' => $meta,
        ], $status);
    }

    public static function error(string $message, int $status, string $code, array $meta = [], ?array $errors = null): JsonResponse
    {
        $payload = [
            'success' => false,
            'data' => null,
            'message' => $message,
            'meta' => $meta === [] ? null : $meta,
            'code' => $code,
        ];

        if ($errors !== null) {
            $payload['errors'] = $errors;
        }

        $response = response()->json($payload, $status);

        if (isset($meta['retry_after'])) {
            $response->headers->set('Retry-After', (string) $meta['retry_after']);
        }

        return $response;
    }
}
