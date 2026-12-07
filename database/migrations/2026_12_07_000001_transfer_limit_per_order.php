<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The limit per order moves from production receipts to the transfer to
     * 05: the supervisor's go-ahead for an order that reached it
     * (transfers_unlocked_*), and the parameter under its new key with the
     * value the administrator had set, if any. The receipts_unlocked_*
     * columns and the old parameter stay as history.
     */
    public function up(): void
    {
        Schema::table('production_orders', function (Blueprint $table) {
            $table->timestampTz('transfers_unlocked_at')->nullable();
            $table->foreignId('transfers_unlocked_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('transfers_unlock_reason', 300)->nullable();
        });

        DB::statement("INSERT INTO app_settings (key, value, updated_by, updated_at)
            SELECT 'transfers.order_limit_percent', value, updated_by, updated_at FROM app_settings WHERE key = 'receipts.order_limit_percent'
            ON CONFLICT (key) DO NOTHING");
    }

    public function down(): void
    {
        DB::table('app_settings')->where('key', 'transfers.order_limit_percent')->delete();

        Schema::table('production_orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('transfers_unlocked_by');
            $table->dropColumn(['transfers_unlocked_at', 'transfers_unlock_reason']);
        });
    }
};
