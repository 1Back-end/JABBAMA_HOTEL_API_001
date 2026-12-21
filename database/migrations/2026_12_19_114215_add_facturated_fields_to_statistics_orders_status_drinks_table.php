<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('statistics_orders_status_drinks', function (Blueprint $table) {
            if (!Schema::hasColumn('statistics_orders_status_drinks', 'facturated_at')) {
                $table->timestamp('facturated_at')->nullable()->index();
            }

            if (!Schema::hasColumn('statistics_orders_status_drinks', 'facturated_by')) {
                $table->unsignedBigInteger('facturated_by')->nullable()->index();
                $table->foreign('facturated_by')
                    ->references('id')
                    ->on('users')
                    ->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        Schema::table('statistics_orders_status_drinks', function (Blueprint $table) {
            if (Schema::hasColumn('statistics_orders_status_drinks', 'facturated_by')) {
                $table->dropForeign(['facturated_by']);
                $table->dropIndex(['facturated_by']);
                $table->dropColumn('facturated_by');
            }

            if (Schema::hasColumn('statistics_orders_status_drinks', 'facturated_at')) {
                $table->dropIndex(['facturated_at']);
                $table->dropColumn('facturated_at');
            }
        });
    }
};
