<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('orders_menu_restaurant_items', 'is_deleted_for_defective')) {
            Schema::table('orders_menu_restaurant_items', function (Blueprint $table) {
                $table->dropColumn('is_deleted_for_defective');
            });
        }

        Schema::table('orders_menu_restaurant_items', function (Blueprint $table) {
            $table->boolean('is_deleted_for_defective')
                ->default(false)
                ->after('quantity_in_defective');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('orders_menu_restaurant_items', 'is_deleted_for_defective')) {
            Schema::table('orders_menu_restaurant_items', function (Blueprint $table) {
                $table->dropColumn('is_deleted_for_defective');
            });
        }
    }
};
