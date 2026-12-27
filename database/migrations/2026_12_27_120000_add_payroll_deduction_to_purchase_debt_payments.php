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
            if (! Schema::hasColumn('purchase_debt_payments', 'employee_payroll_item_id')) {
                $after = Schema::hasColumn('purchase_debt_payments', 'cheque_id') ? 'cheque_id' : 'purchase_id';
                $table->unsignedBigInteger('employee_payroll_item_id')->nullable()->after($after);
                $table->index('employee_payroll_item_id', 'purchase_debt_payments_payroll_item_idx');
            }
            if (! Schema::hasColumn('purchase_debt_payments', 'payroll_deduction_amount')) {
                $after = Schema::hasColumn('purchase_debt_payments', 'cheque_amount') ? 'cheque_amount' : 'cash_amount';
                $table->decimal('payroll_deduction_amount', 15, 2)->default(0)->after($after);
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('purchase_debt_payments')) {
            return;
        }

        Schema::table('purchase_debt_payments', function (Blueprint $table) {
            if (Schema::hasColumn('purchase_debt_payments', 'employee_payroll_item_id')) {
                $table->dropIndex('purchase_debt_payments_payroll_item_idx');
                $table->dropColumn('employee_payroll_item_id');
            }
            if (Schema::hasColumn('purchase_debt_payments', 'payroll_deduction_amount')) {
                $table->dropColumn('payroll_deduction_amount');
            }
        });
    }
};
