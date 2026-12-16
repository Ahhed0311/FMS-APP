<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Some copies of the database lost AUTO_INCREMENT on roles.id (most likely in
 * an export/import), which makes every new role fail with "Field 'id' doesn't
 * have a default value". Put it back.
 *
 * Only on MySQL/MariaDB, and only where it is missing, so it does nothing on a
 * database that is already right. Existing ids are kept; the next new role
 * gets the next free number.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!in_array(DB::getDriverName(), ['mysql', 'mariadb'], true) || !$this->lacksAutoIncrement()) {
            return;
        }

        // role_permissions.role_id references this column. Its type does not
        // change, so the key stays valid; the check only blocks the ALTER.
        Schema::withoutForeignKeyConstraints(function () {
            DB::statement('ALTER TABLE `roles` MODIFY `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT');
        });
    }

    /**
     * Left as is: taking AUTO_INCREMENT away again would only break adding roles.
     */
    public function down(): void
    {
    }

    private function lacksAutoIncrement(): bool
    {
        $column = DB::selectOne(
            "SELECT extra FROM information_schema.columns
             WHERE table_schema = DATABASE() AND table_name = 'roles' AND column_name = 'id'"
        );

        return $column && !str_contains(strtolower($column->extra ?? $column->EXTRA ?? ''), 'auto_increment');
    }
};
