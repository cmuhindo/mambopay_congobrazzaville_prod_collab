<?php

namespace App\Services;

use App\Models\Setting;
use App\Models\User;
use App\Support\PlatformSettings;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Read and write the allowlisted platform settings only.
 *
 * Secrets (SMTP, recaptcha, MoMo, API keys) are never loaded or written here.
 */
class PlatformSettingsService
{
    /**
     * @return array<string, string>
     */
    public function all(): array
    {
        $rows = Setting::query()
            ->whereIn('name', PlatformSettings::allowedNames())
            ->get()
            ->keyBy('name');

        $values = [];

        foreach (PlatformSettings::allowedNames() as $name) {
            $values[$name] = (string) ($rows->get($name)?->value ?? '');
        }

        return $values;
    }

    /**
     * Settings intended for the authenticated customer application only.
     *
     * Secrets and other admin-only keys are never included.
     *
     * @return array<string, string>
     */
    public function customerSafe(): array
    {
        $values = $this->all();

        $social = [];
        foreach (PlatformSettings::socialUrlNames() as $name => $field) {
            $social[$field] = (string) ($values[$name] ?? '');
        }

        return [
            PlatformSettings::CUSTOMER_WEBSITE_URL_FIELD => (string) ($values[PlatformSettings::CUSTOMER_WEBSITE_URL] ?? ''),
            PlatformSettings::CUSTOMER_SOCIAL_FIELD => $social,
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, string>
     */
    public function update(array $input, ?User $actor = null): array
    {
        $changed = [];
        foreach (PlatformSettings::allowedNames() as $name) {
            if (! array_key_exists($name, $input)) {
                continue;
            }

            $value = $input[$name];
            $stored = is_scalar($value) ? (string) $value : '';
            $changed[] = $name;

            $data = [
                'value' => $stored,
                'updated_at' => Carbon::now(),
            ];

            if (Setting::query()->where('name', $name)->exists()) {
                Setting::query()->where('name', $name)->update($data);
            } else {
                $data['name'] = $name;
                $data['created_at'] = Carbon::now();
                Setting::query()->insert($data);
            }

            Cache::put($name, $stored);
        }

        Cache::forget('currency_position');
        Cache::forget('date_format');
        Cache::forget('time_format');
        Cache::forget('language');

        if ($changed !== []) {
            Log::info('Admin updated platform settings', [
                'actor_id' => $actor?->id,
                'keys' => $changed,
            ]);
        }

        return $this->all();
    }
}
