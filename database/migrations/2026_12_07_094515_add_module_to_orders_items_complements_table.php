<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders_items_complements', function (Blueprint $table) {
            if (!Schema::hasColumn('orders_items_complements', 'module')) {
                $table->json('module')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('orders_items_complements', function (Blueprint $table) {
            if (Schema::hasColumn('orders_items_complements', 'module')) {
                $table->dropColumn('module');
            }
        });
    }
};
