<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $tableName = 'statistics_orders_status_menus_restaurants';
        $fkName = 'stat_menu_rest_defective_by_fk';

        if (!Schema::hasTable($tableName)) {
            return;
        }

        Schema::table($tableName, function (Blueprint $table) use ($tableName, $fkName) {
            if (!Schema::hasColumn($tableName, 'make_defective_by')) {
                $table->unsignedBigInteger('make_defective_by')->nullable();
                $table->foreign('make_defective_by', $fkName)
                    ->references('id')
                    ->on('users')
                    ->nullOnDelete();
            }

            if (!Schema::hasColumn($tableName, 'make_defectve_at')) {
                $table->timestamp('make_defectve_at')->nullable();
            }
        });
    }

    public function down(): void
    {
        $tableName = 'statistics_orders_status_menus_restaurants';
        $fkName = 'stat_menu_rest_defective_by_fk';

        if (!Schema::hasTable($tableName)) {
            return;
        }

        Schema::table($tableName, function (Blueprint $table) use ($tableName, $fkName) {
            if (Schema::hasColumn($tableName, 'make_defective_by')) {
                $table->dropForeign($fkName);
            }

            foreach (['make_defective_by', 'make_defectve_at'] as $column) {
                if (Schema::hasColumn($tableName, $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
