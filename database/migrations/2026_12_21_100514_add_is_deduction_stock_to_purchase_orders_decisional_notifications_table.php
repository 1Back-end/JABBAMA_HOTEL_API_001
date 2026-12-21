<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $tableName = 'purchase_orders_decisional_notifications';

        if (Schema::hasColumn($tableName, 'is_deduction_stock')) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->dropColumn('is_deduction_stock');
            });
        }

        Schema::table($tableName, function (Blueprint $table) {
            $table->boolean('is_deduction_stock')
                ->default(false)
                ->after('is_read'); // ajuste la colonne de référence si besoin
        });
    }

    public function down(): void
    {
        $tableName = 'purchase_orders_decisional_notifications';

        if (Schema::hasColumn($tableName, 'is_deduction_stock')) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->dropColumn('is_deduction_stock');
            });
        }
    }
};
