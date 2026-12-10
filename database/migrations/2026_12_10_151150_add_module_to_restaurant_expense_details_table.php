<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('restaurant_expense_details', function (Blueprint $table) {
            if (! Schema::hasColumn('restaurant_expense_details', 'module')) {
                $table->json('module')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('restaurant_expense_details', function (Blueprint $table) {
            if (Schema::hasColumn('restaurant_expense_details', 'module')) {
                $table->dropColumn('module');
            }
        });
    }
};
