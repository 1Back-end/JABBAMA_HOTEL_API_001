<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('notifications_for_decisionals', function (Blueprint $table) {
            if (!Schema::hasColumn('notifications_for_decisionals', 'module')) {
                $table->json('module')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('notifications_for_decisionals', function (Blueprint $table) {
            if (Schema::hasColumn('notifications_for_decisionals', 'module')) {
                $table->dropColumn('module');
            }
        });
    }
};
