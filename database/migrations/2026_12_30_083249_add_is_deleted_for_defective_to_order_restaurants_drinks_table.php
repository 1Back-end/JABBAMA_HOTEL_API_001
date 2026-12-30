<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('order_restaurannts_drinks', 'is_deleted_for_defective')) {
            Schema::table('order_restaurannts_drinks', function (Blueprint $table) {
                $table->dropColumn('is_deleted_for_defective');
            });
        }

        Schema::table('order_restaurannts_drinks', function (Blueprint $table) {
            $table->boolean('is_deleted_for_defective')
                ->default(false)
                ->after('quantity_in_defective');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('order_restaurannts_drinks', 'is_deleted_for_defective')) {
            Schema::table('order_restaurannts_drinks', function (Blueprint $table) {
                $table->dropColumn('is_deleted_for_defective');
            });
        }
    }
};
