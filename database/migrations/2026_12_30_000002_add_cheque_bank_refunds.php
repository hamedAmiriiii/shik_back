<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddChequeBankRefunds extends Migration
{
    public function up()
    {
        if (! Schema::hasColumn('purchase_item_returns', 'cheque_bank_refunded')) {
            Schema::table('purchase_item_returns', function (Blueprint $table) {
                $table->decimal('cheque_bank_refunded', 18, 2)->default(0);
            });
        }
    }

    public function down()
    {
        if (\Illuminate\Support\Facades\DB::table('purchase_item_returns')->where('cheque_bank_refunded', '>', 0)->exists()) {
            throw new RuntimeException('سوابق پرداخت بانکی چک موجود است. حذف ستون‌ها مجاز نیست.');
        }
        Schema::table('purchase_item_returns', function (Blueprint $table) {
            $table->dropColumn(['cheque_bank_refunded']);
        });
    }
}
