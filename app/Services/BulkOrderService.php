<?php

namespace App\Services;

use App\Exceptions\DuplicateBulkOrderException;
use App\Exceptions\DuplicateIntendedVoucherException;
use App\Http\Responses\RestApi;
use App\Models\BulkOrder;
use App\Models\BulkOrderItem;
use App\Models\Customer;
use App\Models\CustomerVoucher;
use App\Models\Merchant;
use App\Models\voucherValidity;
use App\Support\BulkOrderFingerprint;
use App\Support\CongoMsisdn;
use App\Support\CustomerCatalogueQuery;
use App\Support\IntendedVoucherIdentity;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Stores a non-financial bulk submission.
 *
 * Does not create vouchers, call Mobile Money, or send SMS.
 */
class BulkOrderService
{
    public const HEADER = 'Idempotency-Key';

    /**
     * @param  array{client_reference?: ?string, items: list<array<string, mixed>>}  $input
     */
    public function place(Customer $customer, ?string $idempotencyKey, array $input): JsonResponse
    {
        $this->assertValidKey($idempotencyKey);
        $lines = $this->normalizeItems($input['items']);
        $this->assertUniqueFingerprints($lines);

        $clientReference = $input['client_reference'] ?? null;
        $clientReference = is_string($clientReference) && trim($clientReference) !== ''
            ? trim($clientReference)
            : null;
        $merchant = $this->resolveMerchantScope($input);
        $templateVersionId = $this->activeTemplateVersionId();
        $requestHash = BulkOrderFingerprint::request(
            $clientReference,
            $lines,
            $merchant['merchant_scope'],
            $merchant['merchant_id'],
            $templateVersionId,
        );
        $logicalFingerprint = $this->logicalFingerprint($customer, $merchant, $templateVersionId, $lines);

        $existing = $this->findByKey($customer, (string) $idempotencyKey);
        if ($existing !== null) {
            return $this->replayOrConflict($existing, $requestHash, replayStatus: 200);
        }

        try {
            $order = DB::transaction(function () use ($customer, $idempotencyKey, $clientReference, $requestHash, $lines, $merchant, $templateVersionId, $logicalFingerprint) {
                Customer::query()->whereKey($customer->id)->lockForUpdate()->first();
                $raced = $this->findByKey($customer, (string) $idempotencyKey);
                if ($raced !== null) {
                    return $raced;
                }
                if ($logicalFingerprint !== null) {
                    $duplicate = $this->findLogicalDuplicate($customer, $logicalFingerprint);
                    if ($duplicate !== null) {
                        throw new DuplicateBulkOrderException($duplicate);
                    }
                }

                $accepted = $this->withoutDuplicateLines($customer, $merchant, $lines);
                if ($accepted === null) {
                    throw new DuplicateIntendedVoucherException(
                        $this->matchingBulkOrder($customer, $merchant, $lines)
                    );
                }
                $lines = $accepted;

                $pending = 0;
                $assessed = [];
                foreach ($lines as $line) {
                    $assessment = $this->assess($line);
                    if ($assessment['orchestration_state'] === BulkOrderItem::STATE_PENDING) {
                        $pending++;
                    }
                    $assessed[] = $assessment;
                }

                $orderAttributes = [
                    'customer_id' => $customer->id,
                    'client_reference' => $clientReference,
                    'idempotency_key' => $idempotencyKey,
                    'request_hash' => $requestHash,
                    'orchestration_state' => $pending > 0
                        ? BulkOrder::STATE_SUBMITTED
                        : BulkOrder::STATE_FAILED,
                ];
                if ($templateVersionId !== null) {
                    $orderAttributes['template_version_id'] = $templateVersionId;
                }
                if (Schema::hasColumn('bulk_orders', 'merchant_scope')) {
                    $orderAttributes['merchant_scope'] = $merchant['merchant_scope'];
                    $orderAttributes['merchant_id'] = $merchant['merchant_id'];
                }
                if ($logicalFingerprint !== null) {
                    $orderAttributes['logical_upload_fingerprint'] = $logicalFingerprint;
                    $orderAttributes['logical_fingerprint_slot'] = 0;
                }
                $order = BulkOrder::query()->create($orderAttributes);

                foreach ($assessed as $line) {
                    $itemAttributes = [
                        'employee_name' => $line['employee_name'],
                        'employee_msisdn' => $line['employee_msisdn'],
                        'category_id' => $line['category_id'],
                        'validity_id' => $line['validity_id'],
                        'requested_amount' => $line['requested_amount'],
                        'personal_message' => $line['personal_message'] !== '' ? $line['personal_message'] : null,
                        'item_fingerprint' => $line['item_fingerprint'],
                        'customer_voucher_id' => null,
                        'orchestration_state' => $line['orchestration_state'],
                        'rejection_reason' => $line['rejection_reason'],
                    ];
                    if (Schema::hasColumn('bulk_order_items', 'custom_fields')) {
                        $itemAttributes['custom_fields'] = $line['custom_fields'] !== [] ? $line['custom_fields'] : null;
                    }
                    $order->items()->create($itemAttributes);
                }

                return $order->load('items');
            });
        } catch (DuplicateBulkOrderException $e) {
            return $this->duplicateResponse($e->order);
        } catch (DuplicateIntendedVoucherException $e) {
            return $this->intendedVoucherDuplicateResponse($e->order);
        } catch (QueryException $e) {
            if (! $this->isUniqueViolation($e)) {
                throw $e;
            }

            $existing = $this->findByKey($customer, (string) $idempotencyKey);
            if ($existing !== null) {
                return $this->replayOrConflict($existing, $requestHash, replayStatus: 200);
            }
            if ($logicalFingerprint !== null) {
                $duplicate = $this->findLogicalDuplicate($customer, $logicalFingerprint);
                if ($duplicate !== null) {
                    return $this->duplicateResponse($duplicate);
                }
            }

            return RestApi::error('Idempotency key conflict.', 409, 'IDEMPOTENCY_CONFLICT');
        }

        if (! $order->wasRecentlyCreated) {
            return $this->replayOrConflict($order, $requestHash, replayStatus: 200);
        }

        return $this->orderResponse($order, 201, 'Bulk order submitted');
    }

    public function index(Customer $customer, int $page, int $perPage, ?string $state = null, bool $withItems = false): JsonResponse
    {
        if ($state !== null && ! in_array($state, BulkOrder::STATES, true)) {
            return RestApi::error('Unknown bulk order state.', 422, 'INVALID_BULK_ORDER_STATE');
        }

        $query = BulkOrder::query()
            ->where('customer_id', $customer->id)
            ->with($withItems ? ['items.category', 'items.validity'] : ['items']);
        if ($state !== null) {
            $query->where('orchestration_state', $state);
        }
        if (Schema::hasColumn('bulk_orders', 'merchant_id')) {
            $query->with('merchant');
        }
        $paginator = $query
            ->orderByDesc('id')
            ->paginate($perPage, ['*'], 'page', $page);

        return RestApi::success(
            \App\Http\Resources\BulkOrderResource::collection($paginator->items())->resolve(request()),
            'OK',
            200,
            [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ]
        );
    }

    public function show(Customer $customer, int $orderId): JsonResponse
    {
        $order = $this->owned($customer, $orderId);
        if ($order === null) {
            return RestApi::error('Bulk order not found', 404, 'NOT_FOUND');
        }

        return $this->orderResponse($order, 200, 'OK');
    }

    public function items(Customer $customer, int $orderId): JsonResponse
    {
        $order = $this->owned($customer, $orderId);
        if ($order === null) {
            return RestApi::error('Bulk order not found', 404, 'NOT_FOUND');
        }

        return RestApi::success(
            \App\Http\Resources\BulkOrderItemResource::collection($order->items)->resolve(request()),
            'OK'
        );
    }

    public function cancel(Customer $customer, int $orderId): JsonResponse
    {
        return DB::transaction(function () use ($customer, $orderId) {
            $order = BulkOrder::query()
                ->where('customer_id', $customer->id)
                ->whereKey($orderId)
                ->lockForUpdate()
                ->first();

            if ($order === null) {
                return RestApi::error('Bulk order not found', 404, 'NOT_FOUND');
            }

            $order->load('items');
            $blocked = $order->orchestration_state !== BulkOrder::STATE_SUBMITTED
                || $order->items->contains(function (BulkOrderItem $item): bool {
                    return $item->customer_voucher_id !== null
                        || in_array($item->orchestration_state, [
                            BulkOrderItem::STATE_SUBMITTING,
                            BulkOrderItem::STATE_SUBMITTED,
                        ], true);
                });

            if ($blocked) {
                return RestApi::error(
                    'Bulk order has already entered voucher processing.',
                    409,
                    'BULK_ORDER_NOT_CANCELLABLE'
                );
            }

            $order->orchestration_state = BulkOrder::STATE_CANCELLED;
            $order->save();

            return $this->orderResponse($order->fresh('items'), 200, 'Bulk order cancelled');
        });
    }

    private function activeTemplateVersionId(): ?int
    {
        if (! Schema::hasColumn('bulk_orders', 'template_version_id') || ! Schema::hasTable('bulk_template_versions')) {
            return null;
        }

        return app(BulkTemplateService::class)->active()->id;
    }

    private function owned(Customer $customer, int $orderId): ?BulkOrder
    {
        $query = BulkOrder::query()
            ->where('customer_id', $customer->id)
            ->whereKey($orderId)
            ->with(['items.category', 'items.validity']);
        if (Schema::hasColumn('bulk_orders', 'merchant_id')) {
            $query->with('merchant');
        }

        return $query->first();
    }

    private function findByKey(Customer $customer, string $key): ?BulkOrder
    {
        return BulkOrder::query()
            ->where('customer_id', $customer->id)
            ->where('idempotency_key', $key)
            ->with('items')
            ->first();
    }

    /**
     * @param  array{merchant_scope: string, merchant_id: ?int}  $merchant
     * @param  list<array<string, mixed>>  $lines
     */
    private function logicalFingerprint(Customer $customer, array $merchant, ?int $templateVersionId, array $lines): ?string
    {
        if (! Schema::hasColumn('bulk_orders', 'logical_upload_fingerprint')) {
            return null;
        }

        return BulkOrderFingerprint::logicalUpload(
            (int) $customer->id,
            $merchant['merchant_scope'],
            $merchant['merchant_id'],
            $templateVersionId,
            $lines,
            $this->customFieldTypes(),
        );
    }

    /**
     * @return array<string, string>
     */
    private function customFieldTypes(): array
    {
        if (! Schema::hasTable('bulk_template_versions') || ! Schema::hasTable('bulk_template_fields')) {
            return [];
        }

        $types = [];
        foreach (app(BulkTemplateService::class)->active()->fields as $field) {
            if ($field->is_system || ! $field->is_active) {
                continue;
            }
            $types[(string) $field->field_key] = (string) $field->data_type;
        }

        return $types;
    }

    private function findLogicalDuplicate(Customer $customer, string $fingerprint): ?BulkOrder
    {
        return BulkOrder::query()
            ->where('customer_id', $customer->id)
            ->where('logical_upload_fingerprint', $fingerprint)
            ->where('logical_fingerprint_slot', 0)
            ->with('items')
            ->orderBy('id')
            ->first();
    }

    /**
     * Drops lines that repeat an intended voucher. Null means every line was
     * a repeat, so the caller must not create an order.
     *
     * @param  array{merchant_scope: string, merchant_id: ?int}  $merchant
     * @param  list<array<string, mixed>>  $lines
     * @return list<array<string, mixed>>|null
     */
    private function withoutDuplicateLines(Customer $customer, array $merchant, array $lines): ?array
    {
        $rows = app(IntendedVoucherIdentity::class)->assess(
            $customer,
            $merchant['merchant_scope'],
            $merchant['merchant_id'],
            $lines,
        );
        $kept = [];
        foreach ($rows as $row) {
            if ($row['duplicate']) {
                continue;
            }
            $kept[] = $lines[$row['index']];
        }

        return $kept === [] ? null : $kept;
    }

    /**
     * @param  array{merchant_scope: string, merchant_id: ?int}  $merchant
     * @param  list<array<string, mixed>>  $lines
     */
    private function matchingBulkOrder(Customer $customer, array $merchant, array $lines): ?BulkOrder
    {
        $rows = app(IntendedVoucherIdentity::class)->assess(
            $customer,
            $merchant['merchant_scope'],
            $merchant['merchant_id'],
            $lines,
        );
        foreach ($rows as $row) {
            $orderId = $row['existing_order_id'] ?? null;
            if ($orderId === null) {
                continue;
            }
            $order = BulkOrder::query()
                ->where('customer_id', $customer->id)
                ->whereKey($orderId)
                ->first();
            if ($order !== null) {
                return $order;
            }
        }

        return null;
    }

    /**
     * Read-only duplicate check for the upload preview. Does not create an order.
     *
     * @param  array<string, mixed>  $input
     */
    public function validateLines(Customer $customer, array $input): JsonResponse
    {
        $lines = $this->normalizeItems($input['items'] ?? []);
        $merchant = $this->resolveMerchantScope($input);
        $rows = app(IntendedVoucherIdentity::class)->assess(
            $customer,
            $merchant['merchant_scope'],
            $merchant['merchant_id'],
            $lines,
        );

        return RestApi::success([
            'rows' => array_map(static fn (array $row): array => [
                'index' => $row['index'],
                'duplicate' => $row['duplicate'],
                'message' => $row['message'],
            ], $rows),
        ]);
    }

    private function intendedVoucherDuplicateResponse(?BulkOrder $order): JsonResponse
    {
        $extra = [];
        if ($order !== null) {
            $extra['existing_order'] = [
                'id' => (int) $order->id,
                'reference' => 'BO-'.$order->id,
                'created_at' => optional($order->created_at)?->toIso8601String(),
            ];
        }

        return RestApi::error(
            'Duplicate voucher/order detected.',
            409,
            'DUPLICATE_VOUCHER',
            null,
            $extra
        );
    }

    private function duplicateResponse(BulkOrder $order): JsonResponse
    {
        return RestApi::error(
            'This bulk upload matches an existing order.',
            409,
            'DUPLICATE_BULK_ORDER',
            null,
            [
                'existing_order' => [
                    'id' => (int) $order->id,
                    'reference' => 'BO-'.$order->id,
                    'created_at' => optional($order->created_at)?->toIso8601String(),
                ],
            ]
        );
    }

    private function replayOrConflict(BulkOrder $existing, string $requestHash, int $replayStatus): JsonResponse
    {
        if (! hash_equals((string) $existing->request_hash, $requestHash)) {
            return RestApi::error(
                'Idempotency-Key was reused with a different request.',
                409,
                'IDEMPOTENCY_KEY_REUSED'
            );
        }

        return $this->orderResponse($existing, $replayStatus, 'Bulk order replayed');
    }

    private function orderResponse(BulkOrder $order, int $status, string $message): JsonResponse
    {
        if (! $order->relationLoaded('items')) {
            $order->load('items');
        }
        if (Schema::hasColumn('bulk_orders', 'merchant_id') && ! $order->relationLoaded('merchant')) {
            $order->load('merchant');
        }

        return RestApi::success(
            (new \App\Http\Resources\BulkOrderResource($order))->resolve(request()),
            $message,
            $status
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{merchant_scope: string, merchant_id: ?int}
     */
    private function resolveMerchantScope(array $input): array
    {
        $scope = $input['merchant_scope'] ?? BulkOrder::SCOPE_ALL;
        $scope = is_string($scope) ? $scope : BulkOrder::SCOPE_ALL;
        $rawId = $input['merchant_id'] ?? null;
        $merchantId = is_numeric($rawId) ? (int) $rawId : null;

        if ($scope === BulkOrder::SCOPE_ALL) {
            if ($merchantId !== null) {
                throw ValidationException::withMessages([
                    'merchant_id' => ['merchant_id must be empty when merchant scope is All Merchants.'],
                ]);
            }

            return [
                'merchant_scope' => BulkOrder::SCOPE_ALL,
                'merchant_id' => null,
            ];
        }

        if ($scope !== BulkOrder::SCOPE_SPECIFIC || $merchantId === null || $merchantId < 1) {
            throw ValidationException::withMessages([
                'merchant_id' => ['A merchant is required when merchant scope is Specific Merchant.'],
            ]);
        }

        $merchant = CustomerCatalogueQuery::selectableMerchants()->whereKey($merchantId)->first();
        if (! $merchant instanceof Merchant) {
            throw ValidationException::withMessages([
                'merchant_id' => ['That merchant does not exist or is unavailable.'],
            ]);
        }

        return [
            'merchant_scope' => BulkOrder::SCOPE_SPECIFIC,
            'merchant_id' => (int) $merchant->id,
        ];
    }

    private function assertValidKey(?string $key): void
    {
        if (! is_string($key) || ! preg_match('/^[A-Za-z0-9._-]{16,128}$/', $key)) {
            throw ValidationException::withMessages([
                self::HEADER => ['A valid Idempotency-Key header (16-128 characters) is required.'],
            ]);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return list<array{employee_name: string, employee_msisdn: string, category_id: int, validity_id: int, requested_amount: int, personal_message: string, item_fingerprint: string}>
     */
    private function normalizeItems(array $items): array
    {
        $lines = [];
        foreach ($items as $item) {
            $rawMsisdn = trim((string) ($item['employee_msisdn'] ?? ''));
            $canonical = CongoMsisdn::canonical($rawMsisdn);
            $msisdn = $canonical !== '' ? $canonical : $rawMsisdn;
            $message = $item['personal_message'] ?? null;
            $message = is_string($message) ? trim($message) : '';

            $custom = $item['custom_fields'] ?? [];
            $line = [
                'employee_name' => trim((string) ($item['employee_name'] ?? '')),
                'employee_msisdn' => $msisdn,
                'category_id' => (int) $item['category_id'],
                'validity_id' => (int) $item['validity_id'],
                'requested_amount' => (int) $item['amount'],
                'personal_message' => $message,
                'custom_fields' => is_array($custom) ? $custom : [],
            ];
            $line['item_fingerprint'] = BulkOrderFingerprint::item($line);
            $lines[] = $line;
        }

        return $lines;
    }

    /**
     * @param  list<array{item_fingerprint: string}>  $lines
     */
    private function assertUniqueFingerprints(array $lines): void
    {
        $seen = [];
        foreach ($lines as $index => $line) {
            $fingerprint = $line['item_fingerprint'];
            if (isset($seen[$fingerprint])) {
                throw ValidationException::withMessages([
                    'items.'.$index => ['Duplicate employee request in this bulk order.'],
                ]);
            }
            $seen[$fingerprint] = true;
        }
    }

    /**
     * @param  array{employee_name: string, employee_msisdn: string, category_id: int, validity_id: int, requested_amount: int, personal_message: string, item_fingerprint: string}  $line
     * @return array{employee_name: string, employee_msisdn: string, category_id: int, validity_id: int, requested_amount: int, personal_message: string, item_fingerprint: string, orchestration_state: string, rejection_reason: ?string}
     */
    private function assess(array $line): array
    {
        $reason = null;
        if (! CongoMsisdn::isValid($line['employee_msisdn'])) {
            $reason = BulkOrderItem::REASON_INVALID_EMPLOYEE_MSISDN;
        } elseif (Schema::hasTable('bulk_template_versions')
            && app(BulkTemplateService::class)->customFieldError($line['custom_fields'] ?? []) !== null) {
            $reason = BulkOrderItem::REASON_INVALID_CUSTOM_FIELD;
        } elseif (CustomerCatalogueQuery::issuableCategory($line['category_id']) === null) {
            $reason = BulkOrderItem::REASON_INVALID_CATEGORY;
        } elseif (voucherValidity::query()->whereKey($line['validity_id'])->where('status', 'active')->doesntExist()) {
            $reason = BulkOrderItem::REASON_INVALID_VALIDITY;
        } elseif (strlen($line['personal_message']) > CustomerVoucher::PERSONAL_MESSAGE_MAX) {
            $reason = BulkOrderItem::REASON_INVALID_PERSONAL_MESSAGE;
        }

        $line['orchestration_state'] = $reason === null
            ? BulkOrderItem::STATE_PENDING
            : BulkOrderItem::STATE_REJECTED;
        $line['rejection_reason'] = $reason;

        return $line;
    }

    private function isUniqueViolation(QueryException $e): bool
    {
        $sqlState = (string) ($e->errorInfo[0] ?? '');
        $driverCode = (string) ($e->errorInfo[1] ?? '');

        return $sqlState === '23000' && in_array($driverCode, ['1062', '19'], true);
    }
}
