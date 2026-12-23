<?php

namespace App\Support;

use App\Models\StatusEnum;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class SenfSchema
{
    public static function ensure(): void
    {
        static $done = false;
        if ($done) {
            return;
        }

        self::ensurePlaceTable('talars');
        self::ensurePlaceTable('gardens');
        self::ensureCeremoniesTable();
        self::ensureLeavesTable();
        self::ensurePivotTable('ceremony_cameraman');
        self::ensurePivotTable('ceremony_photographer');
        self::ensurePivotTable('ceremony_air_cameraman');
        self::ensureAdminSmsQuotaTable();

        $done = true;
    }

    private static function ensureAdminSmsQuotaTable(): void
    {
        if (Schema::hasTable('senf_admin_sms_quotas')) {
            return;
        }

        Schema::create('senf_admin_sms_quotas', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->unique();
            $table->unsignedInteger('balance')->default(0);
            $table->boolean('gifted')->default(false);
            $table->boolean('low_notified')->default(false);
            $table->timestamps();
        });
    }

    private static function ensurePlaceTable(string $table): void
    {
        if (! Schema::hasTable($table)) {
            Schema::create($table, function (Blueprint $blueprint) {
                $blueprint->id();
                $blueprint->unsignedBigInteger('city_id')->nullable();
                $blueprint->string('name');
                $blueprint->string('phone', 11);
                $blueprint->enum('status', StatusEnum::STATUS)->default(StatusEnum::STATUS[2]);
                $blueprint->timestamps();
            });
        } elseif (! Schema::hasColumn($table, 'city_id')) {
            Schema::table($table, function (Blueprint $blueprint) {
                $blueprint->unsignedBigInteger('city_id')->nullable()->after('id');
            });
        }
    }

    private static function ensureCeremoniesTable(): void
    {
        if (Schema::hasTable('ceremonies')) {
            return;
        }

        Schema::create('ceremonies', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('talar_id');
            $table->unsignedInteger('garden_id');
            $table->unsignedInteger('atelier_id');
            $table->string('groom_full_name');
            $table->string('groom_phone');
            $table->string('groom_national_code');
            $table->timestamp('date');
            $table->enum('status', StatusEnum::STATUS)->default(StatusEnum::STATUS[1]);
            $table->timestamps();
        });
    }

    private static function ensureLeavesTable(): void
    {
        if (Schema::hasTable('leaves')) {
            return;
        }

        Schema::create('leaves', function (Blueprint $table) {
            $table->id();
            $table->timestamp('date_from');
            $table->timestamp('date_to')->nullable();
            $table->enum('status', StatusEnum::STATUS)->default(StatusEnum::STATUS[1]);
            $table->integer('user_id');
            $table->timestamps();
        });
    }

    private static function ensurePivotTable(string $table): void
    {
        if (Schema::hasTable($table)) {
            return;
        }

        Schema::create($table, function (Blueprint $blueprint) {
            $blueprint->id();
            $blueprint->unsignedInteger('ceremony_id');
            $blueprint->unsignedInteger('user_id');
            $blueprint->timestamps();
        });
    }
}
