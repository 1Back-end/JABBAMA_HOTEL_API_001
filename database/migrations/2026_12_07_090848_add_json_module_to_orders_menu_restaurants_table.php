<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('orders_menu_restaurants', 'module')) {
            Schema::table('orders_menu_restaurants', function (Blueprint $table) {
                $table->dropColumn('module');
            });
        }

        Schema::table('orders_menu_restaurants', function (Blueprint $table) {
            $table->json('module')->nullable();
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('orders_menu_restaurants', 'module')) {
            Schema::table('orders_menu_restaurants', function (Blueprint $table) {
                $table->dropColumn('module');
            });
        }
    }
};
