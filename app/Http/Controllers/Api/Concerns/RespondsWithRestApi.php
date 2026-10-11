<?php

namespace App\Http\Controllers\Api\Concerns;

use App\Http\Responses\RestApi;
use App\Support\ApiPagination;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

trait RespondsWithRestApi
{
    protected function restPage(
        Builder $query,
        Request $request,
        string $resourceClass,
        string $message = 'OK',
        string $orderColumn = 'id',
        string $direction = 'asc',
    ): JsonResponse {
        $page = ApiPagination::paginate($query, $request, $orderColumn, $direction);

        return RestApi::success(
            $resourceClass::collection($page->getCollection())->resolve($request),
            $message,
            200,
            ApiPagination::meta($page)
        );
    }

    protected function restItem(mixed $model, string $resourceClass, string $message = 'OK', int $status = 200): JsonResponse
    {
        /** @var JsonResource $resource */
        $resource = new $resourceClass($model);

        return RestApi::success($resource->resolve(request()), $message, $status);
    }

    protected function restMessage(string $message, int $status = 200): JsonResponse
    {
        return RestApi::success(null, $message, $status);
    }

    protected function restNotFound(string $message): JsonResponse
    {
        return RestApi::error($message, 404, 'NOT_FOUND');
    }
}
