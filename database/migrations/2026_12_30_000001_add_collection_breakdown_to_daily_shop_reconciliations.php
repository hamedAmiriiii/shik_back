<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddCollectionBreakdownToDailyShopReconciliations extends Migration
{
    public function up()
    {
        if (! Schema::hasColumn('daily_shop_reconciliations', 'collection_breakdown')) {
            Schema::table('daily_shop_reconciliations', function (Blueprint $table) {
                $table->json('collection_breakdown')->nullable();
            });
        }
    }

    public function down()
    {
        Schema::table('daily_shop_reconciliations', function (Blueprint $table) {
            $table->dropColumn('collection_breakdown');
        });
    }
}
