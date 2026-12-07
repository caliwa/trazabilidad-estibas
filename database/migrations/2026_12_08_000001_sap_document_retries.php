<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A SAP document that had a novelty is retried as a new document once the
     * novelty was corrected: the new one points to the one it replaces, which
     * stays as it was, with its error.
     */
    public function up(): void
    {
        Schema::table('production_receipts', function (Blueprint $table) {
            $table->foreignId('retry_of_id')->nullable()->constrained('production_receipts')->restrictOnDelete();
        });

        Schema::table('inventory_transfers', function (Blueprint $table) {
            $table->foreignId('retry_of_id')->nullable()->constrained('inventory_transfers')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('inventory_transfers', fn (Blueprint $table) => $table->dropConstrainedForeignId('retry_of_id'));
        Schema::table('production_receipts', fn (Blueprint $table) => $table->dropConstrainedForeignId('retry_of_id'));
    }
};
