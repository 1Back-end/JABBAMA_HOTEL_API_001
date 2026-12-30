<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLE = 'statistics_orders_status_menus_restaurants';
    private const FK    = 'stats_ord_del_def_by_fk';
    private const IDX   = 'stats_ord_del_def_by_idx';

    public function up(): void
    {
        $tableName = self::TABLE;
        $fkName    = self::FK;
        $idxName   = self::IDX;

        Schema::table($tableName, function (Blueprint $table) use ($tableName) {
            if (! Schema::hasColumn($tableName, 'deleted_defective_at')) {
                $table->timestamp('deleted_defective_at')->nullable();
            }

            if (! Schema::hasColumn($tableName, 'deleted_defective_by')) {
                $table->unsignedBigInteger('deleted_defective_by')->nullable();
            }
        });

        if (! $this->foreignKeyExists($tableName, $fkName)) {
            if (! $this->indexExists($tableName, 'deleted_defective_by')) {
                Schema::table($tableName, function (Blueprint $table) use ($idxName) {
                    $table->index('deleted_defective_by', $idxName);
                });
            }

            Schema::table($tableName, function (Blueprint $table) use ($fkName) {
                $table->foreign('deleted_defective_by', $fkName)
                    ->references('id')
                    ->on('users')
                    ->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        $tableName = self::TABLE;
        $fkName    = self::FK;
        $idxName   = self::IDX;

        if ($this->foreignKeyExists($tableName, $fkName)) {
            Schema::table($tableName, function (Blueprint $table) use ($fkName) {
                $table->dropForeign($fkName);
            });
        }

        if ($this->indexNameExists($tableName, $idxName)) {
            Schema::table($tableName, function (Blueprint $table) use ($idxName) {
                $table->dropIndex($idxName);
            });
        }

        $columns = array_values(array_filter(
            ['deleted_defective_at', 'deleted_defective_by'],
            fn (string $column) => Schema::hasColumn($tableName, $column)
        ));

        if ($columns !== []) {
            Schema::table($tableName, function (Blueprint $table) use ($columns) {
                $table->dropColumn($columns);
            });
        }
    }

    private function foreignKeyExists(string $table, string $constraintName): bool
    {
        $row = DB::selectOne(
            'SELECT 1
             FROM information_schema.table_constraints
             WHERE constraint_schema = DATABASE()
               AND table_name = ?
               AND constraint_name = ?
               AND constraint_type = "FOREIGN KEY"
             LIMIT 1',
            [$table, $constraintName]
        );

        return $row !== null;
    }

    private function indexExists(string $table, string $column): bool
    {
        $row = DB::selectOne(
            'SELECT 1
             FROM information_schema.statistics
             WHERE table_schema = DATABASE()
               AND table_name = ?
               AND column_name = ?
             LIMIT 1',
            [$table, $column]
        );

        return $row !== null;
    }

    private function indexNameExists(string $table, string $indexName): bool
    {
        $row = DB::selectOne(
            'SELECT 1
             FROM information_schema.statistics
             WHERE table_schema = DATABASE()
               AND table_name = ?
               AND index_name = ?
             LIMIT 1',
            [$table, $indexName]
        );

        return $row !== null;
    }
};
