<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('moadian_shop_settings') || Schema::hasColumn('moadian_shop_settings', 'csr')) {
            return;
        }

        Schema::table('moadian_shop_settings', function (Blueprint $table) {
            $table->text('csr')->nullable()->after('private_key');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('moadian_shop_settings') || ! Schema::hasColumn('moadian_shop_settings', 'csr')) {
            return;
        }

        Schema::table('moadian_shop_settings', function (Blueprint $table) {
            $table->dropColumn('csr');
        });
    }
};
