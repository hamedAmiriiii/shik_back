<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddCityIdToTalarsAndGardensTables extends Migration
{
    /**
     * Run the migrations.
     *
     * @return void
     */
    public function up()
    {
        foreach (['talars', 'gardens'] as $tableName) {
            if (! Schema::hasTable($tableName) || Schema::hasColumn($tableName, 'city_id')) {
                continue;
            }

            Schema::table($tableName, function (Blueprint $table) {
                $table->unsignedBigInteger('city_id')->nullable()->after('id');
                if (Schema::hasTable('cities')) {
                    $table->foreign('city_id')->references('id')->on('cities')->onDelete('set null');
                }
            });
        }
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        foreach (['talars', 'gardens'] as $tableName) {
            if (! Schema::hasTable($tableName) || ! Schema::hasColumn($tableName, 'city_id')) {
                continue;
            }

            try {
                Schema::table($tableName, function (Blueprint $table) {
                    $table->dropForeign(['city_id']);
                });
            } catch (\Throwable $e) {
                // کلید خارجی ممکن است وجود نداشته باشد
            }

            Schema::table($tableName, function (Blueprint $table) {
                $table->dropColumn('city_id');
            });
        }
    }
}
