<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('purchase_debt_payments')) {
            return;
        }

        Schema::table('purchase_debt_payments', function (Blueprint $table) {
            if (! Schema::hasColumn('purchase_debt_payments', 'cheque_id')) {
                $table->unsignedBigInteger('cheque_id')->nullable()->after('shop_account_id');
                $table->index('cheque_id');
            }
            if (! Schema::hasColumn('purchase_debt_payments', 'cheque_amount')) {
                $table->decimal('cheque_amount', 15, 2)->default(0)->after('cash_amount');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('purchase_debt_payments')) {
            return;
        }

        Schema::table('purchase_debt_payments', function (Blueprint $table) {
            if (Schema::hasColumn('purchase_debt_payments', 'cheque_id')) {
                $table->dropIndex(['cheque_id']);
                $table->dropColumn('cheque_id');
            }
            if (Schema::hasColumn('purchase_debt_payments', 'cheque_amount')) {
                $table->dropColumn('cheque_amount');
            }
        });
    }
};
