<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('orders_menu_restaurant_items', 'quantity_in_defective')) {
            Schema::table('orders_menu_restaurant_items', function (Blueprint $table) {
                $table->integer('quantity_in_defective')->default(0);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('orders_menu_restaurant_items', 'quantity_in_defective')) {
            Schema::table('orders_menu_restaurant_items', function (Blueprint $table) {
                $table->dropColumn('quantity_in_defective');
            });
        }
    }
};
