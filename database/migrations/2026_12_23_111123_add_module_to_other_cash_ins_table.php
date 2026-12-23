<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('other_cash_ins', function (Blueprint $table) {
            if (!Schema::hasColumn('other_cash_ins', 'module')) {
                $table->json('module')->nullable()->after('reason_of_cancelled');
            }
        });
    }

    public function down(): void
    {
        Schema::table('other_cash_ins', function (Blueprint $table) {
            if (Schema::hasColumn('other_cash_ins', 'module')) {
                $table->dropColumn('module');
            }
        });
    }
};
