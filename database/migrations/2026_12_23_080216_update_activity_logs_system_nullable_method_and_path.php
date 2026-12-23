<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('activity_logs_system', function (Blueprint $table) {
            $table->string('method', 16)->nullable()->change();
            $table->string('path')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('activity_logs_system', function (Blueprint $table) {
            $table->string('method', 16)->nullable(false)->change();
            $table->string('path')->nullable(false)->change();
        });
    }
};
