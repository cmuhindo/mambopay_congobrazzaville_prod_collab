<?php

namespace App\Http\Responses;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class RestApi
{
    public static function success(mixed $data = null, string $message = 'OK', int $status = 200, ?array $meta = null): JsonResponse
    {
        $payload = [
            'success' => true,
            'data' => $data,
            'message' => $message,
        ];

        if ($meta !== null) {
            $payload['meta'] = $meta;
        }

        return response()->json($payload, $status);
    }

    public static function error(string $message, int $status = 400, string $code = 'ERROR', mixed $errors = null, array $extra = []): JsonResponse
    {
        $payload = [
            'success' => false,
            'message' => $message,
            'code' => $code,
        ];

        if ($errors !== null) {
            $payload['errors'] = $errors;
        }

        foreach ($extra as $key => $value) {
            if (! in_array($key, ['success', 'message', 'code', 'errors'], true)) {
                $payload[$key] = $value;
            }
        }

        return response()->json($payload, $status);
    }

    public static function isUssd(Request $request): bool
    {
        return $request->is('api/v1/ussd/*');
    }

    public static function isFlutterRest(Request $request): bool
    {
        return $request->is('api/*') && ! self::isUssd($request);
    }
}
