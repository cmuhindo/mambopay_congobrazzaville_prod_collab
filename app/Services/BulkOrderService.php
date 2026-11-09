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
use App\Support\BulkMerchantEligibility;
use App\Support\BulkOrderFingerprint;
use App\Support\CongoMsisdn;
use App\Support\CongoVoucherRecipientMsisdn;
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
        $prepared = $this->prepareLines($input);
        $lines = $prepared['lines'];
        $categoryId = $prepared['category_id'];
        $merchant = $prepared['merchant'];
        $this->assertUniqueFingerprints($lines);

        $clientReference = $input['client_reference'] ?? null;
        $clientReference = is_string($clientReference) && trim($clientReference) !== ''
            ? trim($clientReference)
            : null;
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
            $order = DB::transaction(function () use ($customer, $idempotencyKey, $clientReference, $requestHash, $lines, $merchant, $categoryId, $templateVersionId, $logicalFingerprint) {
                Customer::query()->whereKey($customer->id)->lockForUpdate()->first();
                $raced = $this->findByKey($customer, (string) $idempotencyKey);
                if ($raced !== null) {
                    return $raced;
                }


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
                if (Schema::hasColumn('bulk_orders', 'category_id')) {
                    $orderAttributes['category_id'] = $categoryId;
                }
                if ($logicalFingerprint !== null) {
                    $orderAttributes['logical_upload_fingerprint'] = $logicalFingerprint;

                    // Customer row is locked above, serializing slot allocation per customer.
                    $existingSlot = BulkOrder::query()
                        ->where('customer_id', $customer->id)
                        ->where('logical_upload_fingerprint', $logicalFingerprint)
                        ->max('logical_fingerprint_slot');

                    $nextSlot = $existingSlot === null
                        ? 0
                        : ((int) $existingSlot + 1);

                    if ($nextSlot > 255) {
                        throw ValidationException::withMessages([
                            'items' => [
                                'This upload has reached the maximum number of identical submissions.',
                            ],
                        ]);
                    }

                    $orderAttributes['logical_fingerprint_slot'] = $nextSlot;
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
                    if (Schema::hasColumn('bulk_order_items', 'merchant_scope')) {
                        $itemAttributes['merchant_scope'] = $line['merchant_scope'] ?? null;
                        $itemAttributes['merchant_id'] = $line['merchant_id'] ?? null;
                        $itemAttributes['merchant_code'] = $line['merchant_code'] ?? null;
                    }
                    $order->items()->create($itemAttributes);
                }

                return $this->loadItemCatalogues($order);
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
        if (Schema::hasColumn('bulk_orders', 'category_id')) {
            $query->with('category');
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
        if (Schema::hasColumn('bulk_orders', 'category_id')) {
            $query->with('category');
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
        $prepared = $this->prepareLines($input);
        $lines = $prepared['lines'];
        $seen = [];
        $rows = [];

        foreach ($lines as $index => $line) {
            $msisdn = CongoVoucherRecipientMsisdn::canonical(
                (string) ($line['employee_msisdn'] ?? '')
            );
            $categoryId = (int) ($line['category_id'] ?? 0);
            $fingerprint = ($msisdn ?? '').'|'.$categoryId;
            $duplicate = isset($seen[$fingerprint]);

            $rows[] = [
                'index' => $index,
                'duplicate' => $duplicate,
                'message' => $duplicate
                    ? 'Duplicate voucher already exists for this beneficiary.'
                    : null,
            ];

            $seen[$fingerprint] = true;
        }

        return RestApi::success(['rows' => $rows]);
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

    private function loadItemCatalogues(BulkOrder $order): BulkOrder
    {
        $with = ['items'];
        if (Schema::hasTable('voucher_categories')) {
            $with[] = 'items.category';
        }
        if (Schema::hasTable('voucher_validities')) {
            $with[] = 'items.validity';
        }

        return $order->load($with);
    }

    private function orderResponse(BulkOrder $order, int $status, string $message): JsonResponse
    {
        $this->loadItemCatalogues($order);
        if (Schema::hasColumn('bulk_orders', 'merchant_id') && ! $order->relationLoaded('merchant')) {
            $order->load('merchant');
        }
        if (Schema::hasColumn('bulk_orders', 'category_id') && ! $order->relationLoaded('category')) {
            $order->load('category');
        }

        return RestApi::success(
            (new \App\Http\Resources\BulkOrderResource($order))->resolve(request()),
            $message,
            $status
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  list<array<string, mixed>>  $lines
     */
    /**
     * Normalize rows, fill a missing category from the order default, and
     * resolve each row's merchant. Does not write an order.
     *
     * @param  array<string, mixed>  $input
     * @return array{lines: list<array<string, mixed>>, category_id: ?int, merchant: array{merchant_scope: string, merchant_id: ?int}}
     */
    private function prepareLines(array $input): array
    {
        $lines = $this->normalizeItems(is_array($input['items'] ?? null) ? $input['items'] : []);
        $categoryId = $this->resolveCategoryId($input, $lines);
        $lines = $this->applyOrderCategory($lines, $categoryId);
        $merchant = $this->resolveMerchantScope($input);
        $lines = $this->resolveRowMerchants($lines, $merchant);

        return [
            'lines' => $lines,
            'category_id' => $categoryId,
            'merchant' => $merchant,
        ];
    }

    /**
     * The order category is a default for rows that omit one. When every row
     * names the same category, that value is stored on the order. A mixed
     * order stores null because bulk_orders.category_id holds one value.
     *
     * @param  array<string, mixed>  $input
     * @param  list<array<string, mixed>>  $lines
     */
    private function resolveCategoryId(array $input, array $lines): ?int
    {
        $raw = $input['category_id'] ?? null;
        $orderCategory = is_numeric($raw) && (int) $raw > 0 ? (int) $raw : null;
        if ($orderCategory !== null && CustomerCatalogueQuery::issuableCategory($orderCategory) === null) {
            throw ValidationException::withMessages([
                'category_id' => ['That category does not exist or is unavailable for voucher purchase.'],
            ]);
        }

        $seen = [];
        foreach ($lines as $index => $line) {
            $rowCategory = (int) ($line['category_id'] ?? 0);
            if ($rowCategory < 1) {
                if ($orderCategory === null) {
                    throw ValidationException::withMessages([
                        'items.'.$index.'.category_id' => ['Each employee needs a category, or provide one category_id for the order.'],
                    ]);
                }

                continue;
            }
            $seen[$rowCategory] = true;
        }

        if (count($seen) === 1) {
            return (int) array_key_first($seen);
        }

        return $orderCategory !== null && $seen === [] ? $orderCategory : null;
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @return list<array<string, mixed>>
     */
    private function applyOrderCategory(array $lines, ?int $categoryId): array
    {
        $applied = [];
        foreach ($lines as $index => $line) {
            if ((int) ($line['category_id'] ?? 0) < 1) {
                if ($categoryId === null) {
                    throw ValidationException::withMessages([
                        'items.'.$index.'.category_id' => ['Each employee needs a category, or provide one category_id for the order.'],
                    ]);
                }
                $line['category_id'] = $categoryId;
            }
            $applied[] = $line;
        }

        return $applied;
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

        if (BulkMerchantEligibility::findActive($merchantId) === null) {
            throw ValidationException::withMessages([
                'merchant_id' => ['That merchant does not exist or is inactive.'],
            ]);
        }

        return [
            'merchant_scope' => BulkOrder::SCOPE_SPECIFIC,
            'merchant_id' => $merchantId,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @param  array{merchant_scope: string, merchant_id: ?int}  $orderMerchant
     * @return list<array<string, mixed>>
     */
    private function resolveRowMerchants(array $lines, array $orderMerchant): array
    {
        $resolved = [];
        foreach ($lines as $index => $line) {
            if (empty($line['merchant_explicit'])) {
                $line['merchant_scope'] = $orderMerchant['merchant_scope'];
                $line['merchant_id'] = $orderMerchant['merchant_id'];
                $line['merchant_code'] = null;
                if ($orderMerchant['merchant_scope'] === BulkOrder::SCOPE_SPECIFIC) {
                    $this->assertRowMerchant(
                        (int) $orderMerchant['merchant_id'],
                        (int) $line['category_id'],
                        $index,
                        false
                    );
                }
            } else {
                $picked = $this->explicitMerchant($line, $index);
                $line['merchant_scope'] = $picked['merchant_scope'];
                $line['merchant_id'] = $picked['merchant_id'];
                $line['merchant_code'] = $picked['merchant_code'];
                if ($picked['merchant_scope'] === BulkOrder::SCOPE_SPECIFIC) {
                    $this->assertRowMerchant(
                        (int) $picked['merchant_id'],
                        (int) $line['category_id'],
                        $index,
                        true
                    );
                }
            }
            $line['item_fingerprint'] = BulkOrderFingerprint::item($line);
            $resolved[] = $line;
        }

        return $resolved;
    }

    /**
     * @param  array<string, mixed>  $line
     * @return array{merchant_scope: string, merchant_id: ?int, merchant_code: ?string}
     */
    private function explicitMerchant(array $line, int $index): array
    {
        $scope = $line['merchant_scope'] ?? null;
        $scope = is_string($scope) ? $scope : null;
        $id = isset($line['merchant_id']) ? (int) $line['merchant_id'] : 0;
        $code = isset($line['merchant_code']) ? trim((string) $line['merchant_code']) : '';
        if (($scope === null || $scope === '') && ($id > 0 || $code !== '')) {
            $scope = BulkOrder::SCOPE_SPECIFIC;
        }
        if ($scope !== BulkOrder::SCOPE_SPECIFIC) {
            return [
                'merchant_scope' => BulkOrder::SCOPE_ALL,
                'merchant_id' => null,
                'merchant_code' => null,
            ];
        }

        $byId = $id > 0 ? Merchant::query()->whereKey($id)->first() : null;
        $byCode = $code !== '' ? BulkMerchantEligibility::resolveCode($code) : null;
        if ($byId instanceof Merchant && $byCode instanceof Merchant && (int) $byId->id !== (int) $byCode->id) {
            throw ValidationException::withMessages([
                'items.'.$index.'.merchant_code' => ['merchant_id and merchant_code do not refer to the same merchant.'],
            ]);
        }
        $merchant = $byId instanceof Merchant ? $byId : $byCode;
        if (! $merchant instanceof Merchant) {
            throw ValidationException::withMessages([
                'items.'.$index.'.merchant_id' => ['That merchant does not exist or is unavailable for the selected category.'],
            ]);
        }

        $persisted = Schema::hasColumn('merchants', 'merchant_code')
            ? trim((string) $merchant->merchant_code)
            : '';

        return [
            'merchant_scope' => BulkOrder::SCOPE_SPECIFIC,
            'merchant_id' => (int) $merchant->id,
            'merchant_code' => $persisted !== '' ? $persisted : null,
        ];
    }

    private function assertRowMerchant(int $merchantId, int $categoryId, int $index, bool $explicit): void
    {
        $merchant = Merchant::query()->whereKey($merchantId)->first();
        $key = $explicit ? 'items.'.$index.'.merchant_id' : 'merchant_id';
        if (! $merchant instanceof Merchant || $merchant->status !== 'active') {
            throw ValidationException::withMessages([
                $key => ['That merchant does not exist or is inactive.'],
            ]);
        }
        if (! BulkMerchantEligibility::serves($merchant, $categoryId)) {
            $message = 'That merchant does not exist or is unavailable for the selected category.';
            $errors = [$key => [$message]];
            if (! $explicit) {
                $errors['items.'.$index.'.merchant_id'] = [$message];
            }
            throw ValidationException::withMessages($errors);
        }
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
            $canonical = CongoVoucherRecipientMsisdn::canonical($rawMsisdn);
            $msisdn = $canonical ?? $rawMsisdn;
            $message = $item['personal_message'] ?? null;
            $message = is_string($message) ? trim($message) : '';

            $custom = $item['custom_fields'] ?? [];
            $line = [
                'employee_name' => trim((string) ($item['employee_name'] ?? '')),
                'employee_msisdn' => $msisdn,
                'category_id' => (int) ($item['category_id'] ?? 0),
                'validity_id' => (int) $item['validity_id'],
                'requested_amount' => (int) $item['amount'],
                'personal_message' => $message,
                'custom_fields' => is_array($custom) ? $custom : [],
                'merchant_explicit' => false,
            ];
            if (array_key_exists('merchant_scope', $item) && is_string($item['merchant_scope']) && trim($item['merchant_scope']) !== '') {
                $line['merchant_scope'] = trim($item['merchant_scope']);
                $line['merchant_explicit'] = true;
            }
            if (array_key_exists('merchant_id', $item) && $item['merchant_id'] !== null && $item['merchant_id'] !== '') {
                $line['merchant_id'] = (int) $item['merchant_id'];
                $line['merchant_explicit'] = true;
            }
            if (array_key_exists('merchant_code', $item) && is_string($item['merchant_code']) && trim($item['merchant_code']) !== '') {
                $line['merchant_code'] = trim($item['merchant_code']);
                $line['merchant_explicit'] = true;
            }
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
        $msisdn = CongoVoucherRecipientMsisdn::canonical(
            (string) ($line['employee_msisdn'] ?? '')
        );

        $categoryId = (int) ($line['category_id'] ?? 0);
        $fingerprint = $msisdn.'|'.$categoryId;

        if (isset($seen[$fingerprint])) {
            throw ValidationException::withMessages([
                'items.'.$index => [
                    'Duplicate voucher already exists for this beneficiary.',
                ],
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
        if (! CongoVoucherRecipientMsisdn::isValid($line['employee_msisdn'])) {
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
