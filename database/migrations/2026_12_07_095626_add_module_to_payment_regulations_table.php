<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_regulations', function (Blueprint $table) {
            if (!Schema::hasColumn('payment_regulations', 'module')) {
                $table->json('module')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('payment_regulations', function (Blueprint $table) {
            if (Schema::hasColumn('payment_regulations', 'module')) {
                $table->dropColumn('module');
            }
        });
    }
};
