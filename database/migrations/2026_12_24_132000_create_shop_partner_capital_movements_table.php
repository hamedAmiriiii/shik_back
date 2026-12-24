<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateShopPartnerCapitalMovementsTable extends Migration
{
    public function up()
    {
        if (Schema::hasTable('shop_partner_capital_movements')) {
            return;
        }

        Schema::create('shop_partner_capital_movements', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('atelier_id');
            $table->unsignedBigInteger('partner_id')->nullable();
            $table->string('partner_name', 255);
            $table->unsignedBigInteger('shop_account_id');
            $table->string('direction', 8);
            $table->decimal('amount', 15, 2);
            $table->decimal('capital_before', 15, 2)->default(0);
            $table->decimal('capital_after', 15, 2)->default(0);
            $table->date('occurred_on');
            $table->string('user_name', 255)->nullable();
            $table->string('notes', 2000)->nullable();
            $table->timestamps();

            $table->index(['atelier_id', 'occurred_on']);
            $table->index(['shop_account_id', 'occurred_on']);
            $table->index('partner_id');
            $table->foreign('atelier_id')->references('id')->on('ateliers')->cascadeOnDelete();
        });
    }

    public function down()
    {
        Schema::dropIfExists('shop_partner_capital_movements');
    }
}
