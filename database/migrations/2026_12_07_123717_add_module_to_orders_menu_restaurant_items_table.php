<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders_menu_restaurant_items', function (Blueprint $table) {
            if (!Schema::hasColumn('orders_menu_restaurant_items', 'module')) {
                $table->json('module')->nullable();
            }
        });

        DB::table('orders_menu_restaurant_items as i')
            ->join('orders_menu_restaurants as o', 'o.uuid', '=', 'i.order_menu_restaurant_uuid')
            ->whereNotNull('i.order_menu_restaurant_uuid')
            ->update([
                'i.module' => DB::raw('COALESCE(o.module, JSON_ARRAY())'),
            ]);
    }

    public function down(): void
    {
        Schema::table('orders_menu_restaurant_items', function (Blueprint $table) {
            if (Schema::hasColumn('orders_menu_restaurant_items', 'module')) {
                $table->dropColumn('module');
            }
        });
    }
};
