<?php

namespace App\Http\Controllers\Api\WebAdmin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\WebAdminAuth\WebAdminCapabilityAdapter;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Stage 36 Web Admin API authentication. Self-contained so it does not rely on
 * Development-only response, resource or token helpers.
 */
class WebAdminAuthController extends Controller
{
    public function login(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'email' => 'required|email',
            'password' => 'required|string',
            'remember' => 'sometimes|boolean',
            'user_type' => 'prohibited',
            'role' => 'prohibited',
            'abilities' => 'prohibited',
            'status' => 'prohibited',
        ]);

        if ($validator->fails()) {
            $exception = new ValidationException($validator);

            return $this->error($exception->getMessage(), 422, 'VALIDATION_ERROR', $exception->errors());
        }

        $email = strtolower((string) $request->input('email'));
        $user = User::query()->whereRaw('LOWER(email) = ?', [$email])->first();

        if (! $user || ! Hash::check((string) $request->input('password'), (string) $user->password)) {
            Log::info('Web admin login failed', [
                'email' => $email,
                'ip' => $request->ip(),
                'reason' => 'invalid_credentials',
            ]);

            return $this->error('Invalid credentials.', 401, 'INVALID_CREDENTIALS');
        }

        if (! WebAdminCapabilityAdapter::isActive($user)) {
            Log::info('Web admin login rejected', [
                'user_id' => $user->id,
                'ip' => $request->ip(),
                'reason' => 'inactive',
            ]);

            return $this->error('Account inactive', 403, 'ACCOUNT_INACTIVE');
        }

        $remember = $request->boolean('remember');
        $minutes = (int) config($remember ? 'web_admin_auth.token.remember_ttl_minutes' : 'web_admin_auth.token.ttl_minutes');
        $abilities = WebAdminCapabilityAdapter::abilitiesFor($user);
        $issued = $user->createToken(
            (string) config('web_admin_auth.token.name', 'flutter-web'),
            $abilities,
            $minutes > 0 ? now()->addMinutes($minutes) : null,
        );

        Log::info('Web admin login succeeded', [
            'user_id' => $user->id,
            'token_id' => $issued->accessToken->id,
            'ip' => $request->ip(),
            'remember' => $remember,
        ]);

        return response()->json([
            'success' => true,
            'data' => [
                'token' => $issued->plainTextToken,
                'token_type' => 'Bearer',
                'expires_at' => $issued->accessToken->expires_at?->toIso8601String(),
                'abilities' => $abilities,
                'user' => $this->userPayload($user),
            ],
            'message' => 'Authenticated',
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof User) {
            return $this->unauthenticated();
        }

        $token = $user->currentAccessToken();
        if ($token instanceof Model) {
            $token->delete();
        }

        return response()->json(['success' => true, 'data' => null, 'message' => 'Token revoked']);
    }

    public function capabilities(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof User) {
            return $this->unauthenticated();
        }
        if (! WebAdminCapabilityAdapter::isActive($user)) {
            return $this->error('Account inactive', 403, 'ACCOUNT_INACTIVE');
        }

        $capabilities = WebAdminCapabilityAdapter::capabilitiesFor($user);

        return response()->json([
            'success' => true,
            'data' => [
                'user_id' => (int) $user->id,
                'user_type' => (string) $user->user_type,
                'role_slug' => WebAdminCapabilityAdapter::roleSlug($user),
                'role_label' => WebAdminCapabilityAdapter::roleLabel($user),
                'capabilities' => $capabilities,
                'scope' => WebAdminCapabilityAdapter::scopeFor($user, $capabilities),
            ],
            'message' => 'OK',
        ]);
    }

    /**
     * @return array{id: int, name: string, email: string, user_type: string, status: int}
     */
    private function userPayload(User $user): array
    {
        return [
            'id' => (int) $user->id,
            'name' => (string) $user->name,
            'email' => (string) $user->email,
            'user_type' => (string) $user->user_type,
            'status' => (int) $user->status,
        ];
    }

    private function unauthenticated(): JsonResponse
    {
        return $this->error('Unauthorised API User.', 401, 'UNAUTHENTICATED');
    }

    private function error(string $message, int $status, string $code, ?array $errors = null): JsonResponse
    {
        $payload = ['success' => false, 'message' => $message, 'code' => $code];
        if ($errors !== null) {
            $payload['errors'] = $errors;
        }

        return response()->json($payload, $status);
    }
}
