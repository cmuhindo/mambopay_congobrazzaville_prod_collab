<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StoreBulkTemplateFieldRequest;
use App\Http\Requests\Api\V1\UpdateBulkTemplateFieldRequest;
use App\Http\Resources\BulkTemplateFieldResource;
use App\Http\Responses\RestApi;
use App\Models\Customer;
use App\Services\BulkTemplateService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Admin configuration of the bulk CSV template.
 *
 * This does not upload a customer file and does not create vouchers.
 */
class AdminBulkTemplateController extends Controller
{
    public function show(Request $request, BulkTemplateService $templates): JsonResponse
    {
        $this->authorize('configureTemplate', Customer::class);
        $version = $templates->active();

        return RestApi::success([
            'version' => $version->version,
            'is_active' => (bool) $version->is_active,
            'updated_at' => optional($version->updated_at)?->toIso8601String(),
            'fields' => BulkTemplateFieldResource::collection($version->fields)->resolve($request),
        ], 'OK');
    }

    public function store(StoreBulkTemplateFieldRequest $request, BulkTemplateService $templates): JsonResponse
    {
        $this->authorize('configureTemplate', Customer::class);
        $version = $templates->addCustomField($request->validated());

        return RestApi::success([
            'version' => $version->version,
            'fields' => BulkTemplateFieldResource::collection($version->fields)->resolve($request),
        ], 'Template field added', 201);
    }

    public function update(
        UpdateBulkTemplateFieldRequest $request,
        int $field,
        BulkTemplateService $templates
    ): JsonResponse {
        $this->authorize('configureTemplate', Customer::class);
        $version = $templates->updateCustomField($field, $request->validated());

        return RestApi::success([
            'version' => $version->version,
            'fields' => BulkTemplateFieldResource::collection($version->fields)->resolve($request),
        ], 'Template field updated');
    }

    public function reorder(Request $request, BulkTemplateService $templates): JsonResponse
    {
        $this->authorize('configureTemplate', Customer::class);
        $keys = $request->validate([
            'field_keys' => ['required', 'array', 'min:1'],
            'field_keys.*' => ['required', 'string', 'max:64'],
        ])['field_keys'];
        $version = $templates->reorder($keys);

        return RestApi::success([
            'version' => $version->version,
            'fields' => BulkTemplateFieldResource::collection($version->fields)->resolve($request),
        ], 'Template order updated');
    }
}
