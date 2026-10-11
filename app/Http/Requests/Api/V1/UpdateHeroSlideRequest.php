<?php

namespace App\Http\Requests\Api\V1;

use App\Models\CustomerOffering;
use App\Support\HeroSlideCtaTypes;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Validation\Rule;

class UpdateHeroSlideRequest extends AdminApiFormRequest
{
    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:191'],
            'short_description' => ['nullable', 'string', 'max:255'],
            'cta_label' => ['required', 'string', 'max:64'],
            'cta_type' => ['required', 'string', Rule::in(HeroSlideCtaTypes::ALL)],
            'customer_offering_id' => ['nullable', 'integer', 'min:1'],
            'display_order' => ['nullable', 'integer', 'min:0', 'max:9999'],
            'status' => ['required', 'string', Rule::in(['draft', 'active', 'inactive'])],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date', 'after_or_equal:starts_at'],
            'image' => ['nullable', 'file', 'image', 'mimes:jpeg,jpg,png,webp', 'max:2048'],
            'remove_image' => ['nullable', 'boolean'],
            'image_path' => 'prohibited',
            'id' => 'prohibited',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $type = (string) $this->input('cta_type');
            $offeringId = $this->input('customer_offering_id');

            if (HeroSlideCtaTypes::requiresOffering($type)) {
                $id = (int) $offeringId;
                if ($id < 1) {
                    $validator->errors()->add(
                        'customer_offering_id',
                        'An offering CTA must point at an existing offering.'
                    );

                    return;
                }
                if (CustomerOffering::query()->whereKey($id)->doesntExist()) {
                    $validator->errors()->add(
                        'customer_offering_id',
                        'The selected offering does not exist.'
                    );
                }

                return;
            }

            if ($offeringId !== null && $offeringId !== '') {
                $validator->errors()->add(
                    'customer_offering_id',
                    'Only offering CTAs may specify an offering.'
                );
            }
        });
    }
}
