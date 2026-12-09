<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('document_payments')) {
            return;
        }

        Schema::table('document_payments', function (Blueprint $table) {
            if (! Schema::hasColumn('document_payments', 'settlement_batch_id')) {
                $table->string('settlement_batch_id', 36)->nullable()->after('sort_order');
                $table->index('settlement_batch_id');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('document_payments')) {
            return;
        }

        Schema::table('document_payments', function (Blueprint $table) {
            if (Schema::hasColumn('document_payments', 'settlement_batch_id')) {
                $table->dropIndex(['settlement_batch_id']);
                $table->dropColumn('settlement_batch_id');
            }
        });
    }
};
