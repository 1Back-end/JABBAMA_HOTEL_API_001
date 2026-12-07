<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_restaurannts_drinks', function (Blueprint $table) {
            if (!Schema::hasColumn('order_restaurannts_drinks', 'module')) {
                $table->json('module')->nullable();
            }
        });

        DB::table('order_restaurannts_drinks as d')
            ->join('orders_menu_restaurants as o', 'o.uuid', '=', 'd.order_menu_restaurant_uuid')
            ->whereNotNull('d.order_menu_restaurant_uuid')
            ->update([
                'd.module' => DB::raw('COALESCE(o.module, JSON_ARRAY())'),
            ]);
    }

    public function down(): void
    {
        Schema::table('order_restaurannts_drinks', function (Blueprint $table) {
            if (Schema::hasColumn('order_restaurannts_drinks', 'module')) {
                $table->dropColumn('module');
            }
        });
    }
};
