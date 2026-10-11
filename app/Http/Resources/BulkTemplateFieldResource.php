<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class BulkTemplateFieldResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => (int) $this->id,
            'field_key' => $this->field_key,
            'label' => $this->label,
            'description' => $this->description,
            'data_type' => $this->data_type,
            'is_required' => (bool) $this->is_required,
            'display_order' => (int) $this->display_order,
            'is_system' => (bool) $this->is_system,
            'is_active' => (bool) $this->is_active,
            'options' => $this->options,
        ];
    }
}
