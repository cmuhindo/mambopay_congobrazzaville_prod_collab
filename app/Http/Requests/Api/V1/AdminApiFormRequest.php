<?php

namespace App\Http\Requests\Api\V1;

use App\Http\Requests\Concerns\NormalizesCongoMsisdns;
use App\Support\AdminApiAuthorizer;
use Illuminate\Foundation\Http\FormRequest;

abstract class AdminApiFormRequest extends FormRequest
{
    use NormalizesCongoMsisdns;

    public function authorize(): bool
    {
        return AdminApiAuthorizer::isActiveAdmin($this->user());
    }
}
