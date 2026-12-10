<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('expense_payments', function (Blueprint $table) {
            if (! Schema::hasColumn('expense_payments', 'module')) {
                $table->json('module')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('expense_payments', function (Blueprint $table) {
            if (Schema::hasColumn('expense_payments', 'module')) {
                $table->dropColumn('module');
            }
        });
    }
};
