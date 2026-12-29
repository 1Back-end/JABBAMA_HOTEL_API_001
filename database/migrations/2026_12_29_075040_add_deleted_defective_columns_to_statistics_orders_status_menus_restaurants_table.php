<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('statistics_orders_status_menus_restaurants', function (Blueprint $table) {
            if (!Schema::hasColumn('statistics_orders_status_menus_restaurants', 'deleted_defective_at')) {
                $table->timestamp('deleted_defective_at')->nullable();
            }

            if (!Schema::hasColumn('statistics_orders_status_menus_restaurants', 'deleted_defective_by')) {
                $table->unsignedBigInteger('deleted_defective_by')->nullable();
            }

            $table->foreign('deleted_defective_by', 'stats_ord_del_def_by_fk')
                ->references('id')
                ->on('users')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('statistics_orders_status_menus_restaurants', function (Blueprint $table) {
            $table->dropForeign('stats_ord_del_def_by_fk');
            $table->dropColumn(['deleted_defective_at', 'deleted_defective_by']);
        });
    }
};
