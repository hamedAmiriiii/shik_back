<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('moadian_stuff_ids') || ! Schema::hasColumn('moadian_stuff_ids', 'title')) {
            return;
        }

        $info = DB::selectOne(
            'SELECT CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            ['moadian_stuff_ids', 'title']
        );
        if ($info && (int) $info->CHARACTER_MAXIMUM_LENGTH >= 1000) {
            return;
        }

        DB::statement('ALTER TABLE `moadian_stuff_ids` MODIFY COLUMN `title` VARCHAR(1000) NOT NULL');
    }

    public function down(): void
    {
        if (! Schema::hasTable('moadian_stuff_ids') || ! Schema::hasColumn('moadian_stuff_ids', 'title')) {
            return;
        }

        DB::statement('ALTER TABLE `moadian_stuff_ids` MODIFY COLUMN `title` VARCHAR(200) NOT NULL');
    }
};
