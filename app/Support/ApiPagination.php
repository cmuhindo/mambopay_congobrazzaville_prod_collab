<?php

namespace App\Support;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\Request;

final class ApiPagination
{
    public const DEFAULT_PER_PAGE = 15;

    public const MAX_PER_PAGE = 100;

    public static function perPage(Request $request): int
    {
        $requested = (int) $request->input('per_page', self::DEFAULT_PER_PAGE);

        return max(1, min(self::MAX_PER_PAGE, $requested));
    }

    public static function paginate(
        Builder $query,
        Request $request,
        string $orderColumn = 'id',
        string $direction = 'asc',
    ): LengthAwarePaginator {
        $direction = strtolower($direction) === 'desc' ? 'desc' : 'asc';

        $query->orderBy($orderColumn, $direction);
        if ($orderColumn !== 'id') {
            $query->orderBy('id', $direction);
        }

        return $query->paginate(self::perPage($request))->withQueryString();
    }

    public static function paginateQuery(QueryBuilder $query, Request $request): LengthAwarePaginator
    {
        return $query->paginate(self::perPage($request))->withQueryString();
    }

    /**
     * @return array<string, int|null>
     */
    public static function meta(LengthAwarePaginator $paginator): array
    {
        return [
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
            'from' => $paginator->firstItem(),
            'to' => $paginator->lastItem(),
        ];
    }
}
