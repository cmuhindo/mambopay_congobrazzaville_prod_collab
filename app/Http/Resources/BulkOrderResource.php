<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Customer-safe bulk order. Counts come from items. No payment payload.
 */
class BulkOrderResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $scope = $this->merchant_scope ?: \App\Models\BulkOrder::SCOPE_ALL;
        $merchant = null;
        if ($scope === \App\Models\BulkOrder::SCOPE_SPECIFIC && $this->relationLoaded('merchant') && $this->merchant !== null) {
            $merchant = [
                'id' => $this->merchant->id,
                'merchant_name' => $this->merchant->merchant_name,
            ];
        }

        return $this->withRecipientItems([
            'id' => $this->id,
            'client_reference' => $this->client_reference,
            'orchestration_state' => $this->orchestration_state,
            'merchant_scope' => $scope,
            'merchant' => $merchant,
            'counts' => $this->derivedCounts(),
            'created_at' => optional($this->created_at)?->toIso8601String(),
            'updated_at' => optional($this->updated_at)?->toIso8601String(),
        ], $request);
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function withRecipientItems(array $row, Request $request): array
    {
        if ($request->query('view') === 'recipients' && $this->relationLoaded('items')) {
            $row['items'] = BulkOrderItemResource::collection($this->items)->resolve($request);
        }

        return $row;
    }
}
