<?php

namespace App\Http\Controllers\Api\WebAdmin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\WebAdminAuth\WebAdminCapabilityAdapter;
use App\Services\WebAdminReporting\StagingEvoucherReportingAdapter;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Stage 36.1 read-only eVoucher dashboard and activity over the Staging tables.
 *
 * GET only. Never calls voucher issuance, collection, redemption, refund,
 * payout or settlement services.
 */
class WebAdminEvoucherReportingController extends Controller
{
    public const DASHBOARD_FILTERS = ['from', 'to', 'granularity', 'merchant_id'];

    public const ACTIVITY_FILTERS = ['from', 'to', 'merchant_id', 'event', 'status', 'search', 'page', 'per_page'];

    /**
     * Filters the Flutter client may send that the Staging tables cannot honour.
     *
     * @var array<string, string>
     */
    public const UNSUPPORTED_FILTERS = [
        'outlet_id' => 'Staging eVoucher tables have no outlet reference.',
        'agent_id' => 'Staging eVoucher tables have no agent id; only agent name and MSISDN are stored.',
        'category_id' => 'Category filtering is not certified for Staging customer_vouchers.',
        'lifecycle' => 'Lifecycle filtering is not certified for Staging; use event and status.',
        'status' => 'The dashboard does not filter by status; status is supported on activity only.',
    ];

    private const UNAVAILABLE_METRICS = [
        'summary.purchased' => 'No authoritative purchase-success flag: transaction_status is overwritten with redemption text.',
        'lifecycle.purchase' => 'No authoritative purchase-success flag; total voucher rows include failed, pending and other non-purchase outcomes.',
        'summary.expired' => 'customer_vouchers.status has no expired value; current_state "expired" overlaps status "cancelled" and is unverified.',
        'financial.voucher_value' => 'amount may be a running balance; initial_amount was backfilled from amount in 2026 and is not certified as face value.',
        'financial.purchase_fees' => 'Stored fee columns are uncertified; see breakdowns.stored_fees.',
        'financial.total_collected' => 'No stored collected amount; it is not reconstructed from face value plus fees.',
        'financial.verified_channel_collections.individual_vouchers' => 'Unavailable: individual purchase rows have no authoritative purchase-to-payment link. transaction_status is overwritten by redemption, voucher amount is a mutable balance, and external transaction references can be shared across multiple vouchers.',
        'financial.payout_value' => 'Net payout amount is not stored per redemption.',
        'financial.cancellation_fees' => 'No stored cancellation fee.',
        'financial.remaining_value' => 'No authoritative outstanding balance calculation on Staging.',
        'financial.fees' => 'Depends on purchase_fees and cancellation_fees, which are unavailable.',
        'lifecycle.collection' => 'Collection outcome is overwritten on redemption.',
        'lifecycle.expiry' => 'Expiry cannot be separated from cancellation with stored data.',
        'trends.collection' => 'Collection outcome is overwritten on redemption.',
    ];

    private const PROVISIONAL_METRICS = [
        'summary.cancelled' => 'Literal status "cancelled"; may include expiry refunds.',
        'financial.redeemed_value' => 'Sum of voucher_redemptions.amount with status "PAYOUT SUCCESSFUL"; gross of fees.',
        'financial.refunded_value' => 'Sum of voucher_refunds.amount with status PAYOUT SUCCESSFUL; historical completed rows remain unverified.',
        'lifecycle.payout' => 'Count of voucher_redemptions with status "PAYOUT SUCCESSFUL".',
        'lifecycle.cancellation' => 'Literal status "cancelled"; may include expiry refunds.',
        'lifecycle.refund' => 'voucher_refunds with status PAYOUT SUCCESSFUL; historical completed rows remain unverified.',
        'trends.redemptions' => 'Daily sum of voucher_redemptions.amount with status "PAYOUT SUCCESSFUL".',
        'financial.verified_channel_collections' => 'Group, corporate bulk and top-up channels are reported separately from their linked successful payment records. These channels are not a complete platform total; individual voucher collections remain unavailable.',
    ];

    public function dashboard(Request $request): JsonResponse
    {
        if ($denied = $this->authorizeStaff($request, 'dashboard')) {
            return $denied;
        }

        $validated = $this->validateQuery($request, self::DASHBOARD_FILTERS, [
            'granularity' => ['nullable', 'string', Rule::in(['day'])],
        ]);
        if ($validated instanceof JsonResponse) {
            return $validated;
        }
        [$fromDay, $toDay] = $validated;

        $merchantId = $request->filled('merchant_id') ? (int) $request->query('merchant_id') : null;
        $payload = (new StagingEvoucherReportingAdapter($fromDay, $toDay, $merchantId))->dashboard();

        return response()->json([
            'success' => true,
            'data' => array_merge([
                'period' => $this->period($fromDay, $toDay),
                'supported_filters' => self::DASHBOARD_FILTERS,
            ], $payload),
            'message' => 'OK',
            'meta' => [
                'source' => 'staging_native',
                'unavailable_metrics' => self::UNAVAILABLE_METRICS,
                'provisional_metrics' => self::PROVISIONAL_METRICS,
            ],
        ]);
    }

    public function activity(Request $request): JsonResponse
    {
        if ($denied = $this->authorizeStaff($request, 'activity')) {
            return $denied;
        }

        $perPage = config('web_admin_reporting.per_page');
        $validated = $this->validateQuery($request, self::ACTIVITY_FILTERS, [
            'event' => ['nullable', 'string', Rule::in(StagingEvoucherReportingAdapter::EVENTS)],
            'status' => ['nullable', 'string', 'max:64'],
            'search' => ['nullable', 'string', 'max:64'],
            'page' => ['nullable', 'integer', 'min:1', 'max:'.(int) config('web_admin_reporting.max_page')],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:'.(int) $perPage['max']],
        ]);
        if ($validated instanceof JsonResponse) {
            return $validated;
        }
        [$fromDay, $toDay] = $validated;

        $page = (int) ($request->query('page') ?: 1);
        $size = (int) ($request->query('per_page') ?: $perPage['default']);
        $merchantId = $request->filled('merchant_id') ? (int) $request->query('merchant_id') : null;

        $result = (new StagingEvoucherReportingAdapter($fromDay, $toDay, $merchantId))->activity(
            $this->optionalString($request, 'event'),
            $this->optionalString($request, 'status'),
            $this->optionalString($request, 'search'),
            $page,
            $size,
        );

        $total = $result['total'];
        $count = count($result['rows']);
        $first = $count > 0 ? ($page - 1) * $size + 1 : null;

        return response()->json([
            'success' => true,
            'data' => $result['rows'],
            'message' => 'OK',
            'meta' => [
                'current_page' => $page,
                'last_page' => max(1, (int) ceil($total / $size)),
                'per_page' => $size,
                'total' => $total,
                'from' => $first,
                'to' => $first === null ? null : $first + $count - 1,
                'period' => $this->period($fromDay, $toDay),
                'supported_filters' => self::ACTIVITY_FILTERS,
                'source' => 'staging_native',
            ],
        ]);
    }

    private function authorizeStaff(Request $request, string $endpoint): ?JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof User) {
            return $this->error('Unauthorised API User.', 401, 'UNAUTHENTICATED');
        }
        if (! WebAdminCapabilityAdapter::isActive($user)) {
            return $this->error('Account inactive', 403, 'ACCOUNT_INACTIVE');
        }

        $required = (array) config("web_admin_reporting.required_capabilities.{$endpoint}", []);
        $missing = array_values(array_diff($required, WebAdminCapabilityAdapter::capabilitiesFor($user)));
        if ($required === [] || $missing !== []) {
            return $this->error('Forbidden', 403, 'FORBIDDEN');
        }

        return null;
    }

    /**
     * @param  list<string>  $allowed
     * @param  array<string, mixed>  $rules
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}|JsonResponse
     */
    private function validateQuery(Request $request, array $allowed, array $rules): array|JsonResponse
    {
        $query = $request->query();

        $unsupported = [];
        foreach (array_keys($query) as $key) {
            if (! in_array($key, $allowed, true)) {
                $unsupported[$key] = [self::UNSUPPORTED_FILTERS[$key] ?? 'This filter is not supported.'];
            }
        }
        if ($unsupported !== []) {
            return $this->error('Unsupported filter.', 422, 'UNSUPPORTED_FILTER', $unsupported);
        }

        $validator = Validator::make($query, array_merge([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'merchant_id' => ['nullable', 'integer', 'min:1'],
        ], $rules));
        if ($validator->fails()) {
            $exception = new ValidationException($validator);

            return $this->error($exception->getMessage(), 422, 'VALIDATION_ERROR', $exception->errors());
        }

        $timezone = StagingEvoucherReportingAdapter::reportTimezone();
        $today = CarbonImmutable::now($timezone)->startOfDay();
        $toDay = $request->filled('to')
            ? CarbonImmutable::createFromFormat('!Y-m-d', (string) $request->query('to'), $timezone)
            : $today;
        $fromDay = $request->filled('from')
            ? CarbonImmutable::createFromFormat('!Y-m-d', (string) $request->query('from'), $timezone)
            : $toDay->subDays((int) config('web_admin_reporting.default_window_days', 30) - 1);

        if ($fromDay->greaterThan($toDay)) {
            return $this->error('The from date must be on or before the to date.', 422, 'VALIDATION_ERROR', [
                'from' => ['The from date must be on or before the to date.'],
            ]);
        }

        $maxDays = (int) config('web_admin_reporting.max_window_days', 366);
        if ((int) round(abs($fromDay->diffInDays($toDay))) + 1 > $maxDays) {
            return $this->error("The period may not exceed {$maxDays} days.", 422, 'VALIDATION_ERROR', [
                'from' => ["The period may not exceed {$maxDays} days."],
            ]);
        }

        return [$fromDay, $toDay];
    }

    /**
     * @return array<string, string>
     */
    private function period(CarbonImmutable $fromDay, CarbonImmutable $toDay): array
    {
        return [
            'from' => $fromDay->startOfDay()->toIso8601String(),
            'to' => $toDay->endOfDay()->toIso8601String(),
            'timezone' => StagingEvoucherReportingAdapter::reportTimezone(),
            'granularity' => 'day',
        ];
    }

    private function optionalString(Request $request, string $key): ?string
    {
        $value = $request->query($key);

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    private function error(string $message, int $status, string $code, ?array $errors = null): JsonResponse
    {
        $payload = ['success' => false, 'message' => $message, 'code' => $code];
        if ($errors !== null) {
            $payload['errors'] = $errors;
        }

        return response()->json($payload, $status);
    }
}
