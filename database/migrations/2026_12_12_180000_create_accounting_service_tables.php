<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateAccountingServiceTables extends Migration
{
    public function up()
    {
        if (! Schema::hasTable('accounting_service_addons')) {
            Schema::create('accounting_service_addons', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('title');
                $table->unsignedBigInteger('price_rial')->default(0);
                $table->boolean('is_active')->default(true);
                $table->unsignedSmallInteger('sort_order')->default(0);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('accounting_service_offers')) {
            Schema::create('accounting_service_offers', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('atelier_id');
                // requested | configured | signed | cancelled
                $table->string('status', 32)->default('requested');
                $table->unsignedBigInteger('base_fee_rial')->nullable();
                $table->date('service_starts_on')->nullable();
                $table->date('service_ends_on')->nullable();
                $table->unsignedTinyInteger('payment_day')->default(24);
                $table->unsignedInteger('contract_number')->nullable();
                $table->string('employer_name')->nullable();
                $table->string('employer_national_id', 20)->nullable();
                $table->string('employer_address')->nullable();
                $table->string('employer_phone', 20)->nullable();
                $table->text('admin_note')->nullable();
                $table->timestamp('requested_at')->nullable();
                $table->timestamp('configured_at')->nullable();
                $table->unsignedBigInteger('requested_by_user_id')->nullable();
                $table->unsignedBigInteger('configured_by_user_id')->nullable();
                $table->timestamps();

                $table->index('atelier_id');
                $table->index('status');
                $table->unique('contract_number', 'accounting_service_offers_contract_number_unique');
            });
        }

        if (! Schema::hasTable('accounting_service_offer_items')) {
            Schema::create('accounting_service_offer_items', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('offer_id');
                $table->unsignedBigInteger('addon_id')->nullable();
                $table->string('title');
                $table->unsignedBigInteger('price_rial')->default(0);
                $table->unsignedSmallInteger('sort_order')->default(0);
                $table->timestamps();

                $table->index('offer_id');
            });
        }

        if (! Schema::hasTable('accounting_service_contracts')) {
            Schema::create('accounting_service_contracts', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('atelier_id');
                $table->unsignedBigInteger('offer_id');
                $table->unsignedInteger('contract_number');
                $table->string('contract_version', 20)->default('1');
                $table->unsignedBigInteger('monthly_fee_rial');
                $table->date('service_starts_on');
                $table->date('service_ends_on')->nullable();
                $table->unsignedTinyInteger('payment_day')->default(24);
                $table->json('snapshot')->nullable();
                $table->unsignedBigInteger('user_id')->nullable();
                $table->string('phone', 20)->nullable();
                $table->string('method', 32)->default('sms_otp');
                $table->string('ip', 64)->nullable();
                $table->string('user_agent', 255)->nullable();
                $table->timestamp('signed_at')->nullable();
                // active | ended | cancelled
                $table->string('status', 32)->default('active');
                $table->timestamps();

                $table->index('atelier_id');
                $table->unique('offer_id', 'accounting_service_contracts_offer_id_unique');
                $table->unique('contract_number', 'accounting_service_contracts_contract_number_unique');
            });
        }

        if (! Schema::hasTable('accounting_service_invoices')) {
            Schema::create('accounting_service_invoices', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('atelier_id');
                $table->unsignedBigInteger('contract_id');
                $table->string('period_key', 16);
                $table->string('period_label', 64)->nullable();
                $table->unsignedBigInteger('amount_rial');
                $table->date('due_on')->nullable();
                // unpaid | paid | waived
                $table->string('status', 32)->default('unpaid');
                $table->unsignedBigInteger('gateway_payment_id')->nullable();
                $table->timestamp('paid_at')->nullable();
                $table->timestamps();

                $table->index('atelier_id');
                $table->index('status');
                $table->unique(['contract_id', 'period_key'], 'accounting_service_invoices_contract_period_unique');
            });
        }
    }

    public function down()
    {
        Schema::dropIfExists('accounting_service_invoices');
        Schema::dropIfExists('accounting_service_contracts');
        Schema::dropIfExists('accounting_service_offer_items');
        Schema::dropIfExists('accounting_service_offers');
        Schema::dropIfExists('accounting_service_addons');
    }
}
