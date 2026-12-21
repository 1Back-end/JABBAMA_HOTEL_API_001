<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('statistics_orders_status_menus_restaurants', function (Blueprint $table) {
            if (!Schema::hasColumn('statistics_orders_status_menus_restaurants', 'facturated_at')) {
                $table->timestamp('facturated_at')->nullable()->index();
            }

            if (!Schema::hasColumn('statistics_orders_status_menus_restaurants', 'facturated_by')) {
                $table->foreignId('facturated_by')
                    ->nullable()
                    ->constrained('users', 'id', 'stats_menus_rest_facturated_by_fk')
                    ->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        Schema::table('statistics_orders_status_menus_restaurants', function (Blueprint $table) {
            if (Schema::hasColumn('statistics_orders_status_menus_restaurants', 'facturated_by')) {
                $table->dropForeign('stats_menus_rest_facturated_by_fk');
                $table->dropColumn('facturated_by');
            }

            if (Schema::hasColumn('statistics_orders_status_menus_restaurants', 'facturated_at')) {
                $table->dropIndex(['facturated_at']);
                $table->dropColumn('facturated_at');
            }
        });
    }
};
