<?php

namespace App\Http\Requests\Api\V1;

use App\Support\HeroSliderSettings;

class UpdateHeroSliderSettingsRequest extends AdminApiFormRequest
{
    public function rules(): array
    {
        return [
            'autoplay' => ['required', 'boolean'],
            'delay_seconds' => [
                'required',
                'integer',
                'min:'.HeroSliderSettings::MIN_DELAY,
                'max:'.HeroSliderSettings::MAX_DELAY,
            ],
        ];
    }
}
