<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('order_restaurannts_drinks', 'quantity_in_defective')) {
            Schema::table('order_restaurannts_drinks', function (Blueprint $table) {
                $table->integer('quantity_in_defective')->default(0);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('order_restaurannts_drinks', 'quantity_in_defective')) {
            Schema::table('order_restaurannts_drinks', function (Blueprint $table) {
                $table->dropColumn('quantity_in_defective');
            });
        }
    }
};
