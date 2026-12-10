<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cash_receipt_types', function (Blueprint $table) {
            if (Schema::hasColumn('cash_receipt_types', 'module')) {
                $table->dropColumn('module');
            }
        });

        Schema::table('cash_receipt_types', function (Blueprint $table) {
            $table->json('module')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('cash_receipt_types', function (Blueprint $table) {
            if (Schema::hasColumn('cash_receipt_types', 'module')) {
                $table->dropColumn('module');
            }
        });
    }
};
