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
            if (! Schema::hasColumn('purchase_debt_payments', 'settlement_batch_id')) {
                $table->string('settlement_batch_id', 36)->nullable()->after('note');
                $table->index('settlement_batch_id');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('purchase_debt_payments')) {
            return;
        }

        Schema::table('purchase_debt_payments', function (Blueprint $table) {
            if (Schema::hasColumn('purchase_debt_payments', 'settlement_batch_id')) {
                $table->dropIndex(['settlement_batch_id']);
                $table->dropColumn('settlement_batch_id');
            }
        });
    }
};
