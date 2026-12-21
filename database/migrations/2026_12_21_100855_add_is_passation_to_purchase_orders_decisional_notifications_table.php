<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $tableName = 'purchase_orders_decisional_notifications';

        if (Schema::hasColumn($tableName, 'is_passation')) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->dropColumn('is_passation');
            });
        }

        Schema::table($tableName, function (Blueprint $table) {
            $table->boolean('is_passation')
                ->default(false)
                ->after('is_deduction_stock'); // ajuste selon ta structure actuelle
        });
    }

    public function down(): void
    {
        $tableName = 'purchase_orders_decisional_notifications';

        if (Schema::hasColumn($tableName, 'is_passation')) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->dropColumn('is_passation');
            });
        }
    }
};
