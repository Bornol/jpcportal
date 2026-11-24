<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Department KPIs support "No plan" in the UI, so the plan link must be
 * optional. This migration:
 *   - makes department_targets.department_plan_id nullable;
 *   - keeps the foreign key and changes its delete rule to ON DELETE SET NULL
 *     so deleting a plan does not delete or orphan its KPIs.
 *
 * It is additive and safe: no rows are removed or rewritten. Existing
 * non-null links are preserved.
 */
return new class extends Migration
{
    private const TABLE = 'department_targets';

    private const COLUMN = 'department_plan_id';

    private const FOREIGN_KEY = 'department_targets_department_plan_id_foreign';

    public function up(): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'sqlite') {
            // Fresh test databases already create this column nullable via the
            // base migration. Skip the ALTER when it is already optional.
            if (! $this->sqliteColumnIsNullable()) {
                Schema::table(self::TABLE, function (Blueprint $table) {
                    $table->foreignId(self::COLUMN)->nullable()->change();
                });
            }

            return;
        }

        $database = DB::connection()->getDatabaseName();

        $column = DB::selectOne(
            'SELECT IS_NULLABLE FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            [$database, self::TABLE, self::COLUMN],
        );

        $foreignKey = DB::selectOne(
            'SELECT CONSTRAINT_NAME, DELETE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS
             WHERE CONSTRAINT_SCHEMA = ? AND TABLE_NAME = ? AND CONSTRAINT_NAME = ?',
            [$database, self::TABLE, self::FOREIGN_KEY],
        );

        $needsDrop = $foreignKey !== null && $foreignKey->DELETE_RULE !== 'SET NULL';
        $needsRecreate = $foreignKey === null || $needsDrop;

        if ($needsDrop) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->dropForeign([self::COLUMN]);
            });
        }

        if ($column !== null && $column->IS_NULLABLE === 'NO') {
            DB::statement(sprintf(
                'ALTER TABLE `%s` MODIFY `%s` BIGINT UNSIGNED NULL',
                self::TABLE,
                self::COLUMN,
            ));
        }

        if ($needsRecreate) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->foreign(self::COLUMN)
                    ->references('id')
                    ->on('department_plans')
                    ->nullOnDelete()
                    ->cascadeOnUpdate();
            });
        }
    }

    public function down(): void
    {
        // Restoring NOT NULL is only safe when every KPI has a plan. Keep the
        // schema usable instead of failing the rollback on nullable rows.
        if (DB::table(self::TABLE)->whereNull(self::COLUMN)->exists()) {
            return;
        }

        $driver = DB::connection()->getDriverName();

        if ($driver === 'sqlite') {
            if ($this->sqliteColumnIsNullable()) {
                Schema::table(self::TABLE, function (Blueprint $table) {
                    $table->foreignId(self::COLUMN)->nullable(false)->change();
                });
            }

            return;
        }

        Schema::table(self::TABLE, function (Blueprint $table) {
            $table->dropForeign([self::COLUMN]);
        });

        DB::statement(sprintf(
            'ALTER TABLE `%s` MODIFY `%s` BIGINT UNSIGNED NOT NULL',
            self::TABLE,
            self::COLUMN,
        ));

        Schema::table(self::TABLE, function (Blueprint $table) {
            $table->foreign(self::COLUMN)
                ->references('id')
                ->on('department_plans')
                ->restrictOnDelete()
                ->cascadeOnUpdate();
        });
    }

    private function sqliteColumnIsNullable(): bool
    {
        foreach (DB::select('PRAGMA table_info("'.self::TABLE.'")') as $column) {
            if ($column->name === self::COLUMN) {
                // SQLite exposes 0 for NOT NULL and 1 for nullable.
                return (int) $column->notnull === 0;
            }
        }

        return false;
    }
};
