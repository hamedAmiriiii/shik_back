<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class CreateDailyShopBalanceChecks extends Migration
{
    public function up()
    {
        if (! Schema::hasTable('daily_shop_balance_checks')) {
            Schema::create('daily_shop_balance_checks', function ($table) {
                $table->id();
                $table->unsignedBigInteger('atelier_id');
                $table->date('date');
                $table->unsignedBigInteger('user_id');
                $table->string('actor');
                $table->json('balances');
                $table->unsignedInteger('difference_count');
                $table->text('notes')->nullable();
                $table->dateTime('created_at');
                $table->index(['atelier_id', 'date', 'id'], 'balance_checks_day');
            });
        }
    }

    public function down()
    {
        if (DB::table('daily_shop_balance_checks')->exists()) {
            throw new RuntimeException('ابتدا سوابق کنترل مانده را بررسی کنید.');
        }
        Schema::dropIfExists('daily_shop_balance_checks');
    }
}
