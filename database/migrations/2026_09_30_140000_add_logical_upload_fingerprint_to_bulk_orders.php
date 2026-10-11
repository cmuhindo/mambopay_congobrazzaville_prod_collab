<?php

use App\Support\BulkOrderFingerprint;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Records a logical upload fingerprint without deleting historical orders.
 *
 * Existing duplicate uploads keep their rows. They receive the same
 * fingerprint and distinct slots so the unique index can be created.
 * A later identical upload uses slot 0 and is rejected when that slot
 * is already taken. Historical rows are not merged, cancelled, or removed.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('bulk_orders')) {
            return;
        }

        if (! Schema::hasColumn('bulk_orders', 'logical_upload_fingerprint')) {
            Schema::table('bulk_orders', function (Blueprint $table) {
                $table->char('logical_upload_fingerprint', 64)->nullable();
            });
        }
        if (! Schema::hasColumn('bulk_orders', 'logical_fingerprint_slot')) {
            Schema::table('bulk_orders', function (Blueprint $table) {
                $table->unsignedTinyInteger('logical_fingerprint_slot')->default(0);
            });
        }

        $this->backfill();

        Schema::table('bulk_orders', function (Blueprint $table) {
            $table->unique(
                ['customer_id', 'logical_upload_fingerprint', 'logical_fingerprint_slot'],
                'bulk_orders_customer_logical_unique'
            );
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('bulk_orders')) {
            return;
        }

        Schema::table('bulk_orders', function (Blueprint $table) {
            if (Schema::hasColumn('bulk_orders', 'logical_upload_fingerprint')) {
                $table->dropUnique('bulk_orders_customer_logical_unique');
            }
        });
        Schema::table('bulk_orders', function (Blueprint $table) {
            if (Schema::hasColumn('bulk_orders', 'logical_fingerprint_slot')) {
                $table->dropColumn('logical_fingerprint_slot');
            }
            if (Schema::hasColumn('bulk_orders', 'logical_upload_fingerprint')) {
                $table->dropColumn('logical_upload_fingerprint');
            }
        });
    }

    private function backfill(): void
    {
        $hasCustom = Schema::hasColumn('bulk_order_items', 'custom_fields');
        $hasScope = Schema::hasColumn('bulk_orders', 'merchant_scope');
        $hasMerchant = Schema::hasColumn('bulk_orders', 'merchant_id');
        $hasTemplate = Schema::hasColumn('bulk_orders', 'template_version_id');
        $orders = DB::table('bulk_orders')->orderBy('id')->get();
        $groups = [];
        foreach ($orders as $order) {
            $items = DB::table('bulk_order_items')
                ->where('bulk_order_id', $order->id)
                ->get()
                ->map(static function (object $item) use ($hasCustom): array {
                    $custom = $hasCustom ? ($item->custom_fields ?? null) : null;
                    if (is_string($custom)) {
                        $decoded = json_decode($custom, true);
                        $custom = is_array($decoded) ? $decoded : [];
                    }

                    return [
                        'employee_name' => $item->employee_name,
                        'employee_msisdn' => $item->employee_msisdn,
                        'category_id' => $item->category_id,
                        'validity_id' => $item->validity_id,
                        'requested_amount' => $item->requested_amount,
                        'personal_message' => $item->personal_message,
                        'custom_fields' => is_array($custom) ? $custom : [],
                    ];
                })
                ->all();

            $fingerprint = BulkOrderFingerprint::logicalUpload(
                (int) $order->customer_id,
                $hasScope ? ($order->merchant_scope ?? null) : null,
                $hasMerchant && $order->merchant_id !== null ? (int) $order->merchant_id : null,
                $hasTemplate && $order->template_version_id !== null ? (int) $order->template_version_id : null,
                $items,
            );
            $groups[$order->customer_id.'|'.$fingerprint][] = [
                'id' => (int) $order->id,
                'fingerprint' => $fingerprint,
            ];
        }

        foreach ($groups as $rows) {
            usort($rows, static fn (array $left, array $right): int => $left['id'] <=> $right['id']);
            foreach ($rows as $slot => $row) {
                DB::table('bulk_orders')->where('id', $row['id'])->update([
                    'logical_upload_fingerprint' => $row['fingerprint'],
                    'logical_fingerprint_slot' => $slot,
                ]);
            }
        }
    }
};
