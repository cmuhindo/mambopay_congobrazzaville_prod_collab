<?php

namespace App\Http\Controllers\Api\WebAdmin;

use App\Http\Controllers\Controller;
use App\Support\Capabilities;
use App\Support\PermissionRegistry;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AdminSettingsController extends Controller
{
    private const FIELDS = [
        'company_name', 'site_title', 'phone', 'email', 'timezone', 'language',
        'address', 'backend_direction', 'currency_position', 'date_format',
        'time_format', 'customer_website_url', 'social_facebook_url',
        'social_instagram_url', 'social_tiktok_url', 'social_whatsapp_url',
        'social_x_url', 'social_youtube_url',
    ];

    private function viewGuard(Request $request): void
    {
        abort_unless(
            PermissionRegistry::has($request->user(), Capabilities::SETTINGS_VIEW),
            403
        );
    }

    private function writeGuard(Request $request): void
    {
        abort_unless(
            $request->user()?->user_type === config('web_admin_auth.super_admin_user_type', 'super_admin')
            && PermissionRegistry::has($request->user(), Capabilities::SETTINGS_UPDATE),
            403
        );
    }

    private function values(): array
    {
        $stored = DB::table('settings')->whereIn('name', self::FIELDS)->pluck('value', 'name')->all();
        $result = [];
        foreach (self::FIELDS as $field) {
            $result[$field] = isset($stored[$field]) ? (string) $stored[$field] : '';
        }
        return $result;
    }

    public function show(Request $request)
    {
        $this->viewGuard($request);

        return response()->json([
            'success' => true, 'data' => $this->values(),
            'message' => 'Settings retrieved.', 'meta' => null,
        ]);
    }

    public function update(Request $request)
    {
        $this->writeGuard($request);

        $unknown = array_diff(array_keys($request->all()), self::FIELDS);
        if ($unknown !== []) {
            throw ValidationException::withMessages([
                'settings' => ['Unsupported settings fields were supplied.'],
            ]);
        }

        $rules = [
            'company_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'site_title' => ['sometimes', 'nullable', 'string', 'max:255'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:50'],
            'email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'timezone' => ['sometimes', 'nullable', 'timezone'],
            'language' => ['sometimes', 'nullable', Rule::in(['English', 'French'])],
            'address' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'backend_direction' => ['sometimes', 'nullable', Rule::in(['ltr', 'rtl'])],
            'currency_position' => ['sometimes', 'nullable', Rule::in(['left', 'right'])],
            'date_format' => ['sometimes', 'nullable', Rule::in([
                'Y-m-d', 'd-m-Y', 'd/m/Y', 'm-d-Y', 'm.d.Y', 'm/d/Y',
                'd.m.Y', 'd/M/Y', 'd M, Y',
            ])],
            'time_format' => ['sometimes', 'nullable', Rule::in(['12', '24', 'H:i', 'h:i A', 'h:i a'])],
            'customer_website_url' => ['sometimes', 'nullable', 'url', 'max:2048'],
        ];
        foreach ([
            'social_facebook_url', 'social_instagram_url', 'social_tiktok_url',
            'social_whatsapp_url', 'social_x_url', 'social_youtube_url',
        ] as $field) {
            $rules[$field] = ['sometimes', 'nullable', 'url', 'max:2048'];
        }
        $data = $request->validate($rules);

        DB::transaction(function () use ($data): void {
            foreach ($data as $name => $value) {
                // Laravel converts empty strings to null before validation.
                // The settings.value column is NOT NULL, so persist empty
                // optional settings as empty strings instead of SQL NULL.
                $storedValue = $value ?? '';

                $existing = DB::table('settings')->where('name', $name)->first(['id']);
                if ($existing) {
                    DB::table('settings')->where('id', $existing->id)->update([
                        'value' => $storedValue, 'updated_at' => now(),
                    ]);
                } else {
                    DB::table('settings')->insert([
                        'name' => $name, 'value' => $storedValue,
                        'created_at' => now(), 'updated_at' => now(),
                    ]);
                }
            }
        });

        // Match the legacy settings controller's cache invalidation for the
        // fields it explicitly forgets, and invalidate all changed keys.
        foreach (array_keys($data) as $key) {
            Cache::forget($key);
        }
        foreach (['currency_position', 'currency', 'date_format', 'time_format', 'language'] as $key) {
            Cache::forget($key);
        }

        return $this->show($request);
    }
}
