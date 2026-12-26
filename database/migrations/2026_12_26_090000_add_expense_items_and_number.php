<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AddExpenseItemsAndNumber extends Migration
{
    public function up()
    {
        if (Schema::hasTable('expenses')) {
            Schema::table('expenses', function (Blueprint $table) {
                if (! Schema::hasColumn('expenses', 'number')) {
                    $table->unsignedInteger('number')->nullable()->after('id');
                }
                if (! Schema::hasColumn('expenses', 'description')) {
                    $table->text('description')->nullable()->after('title');
                }
                if (! Schema::hasColumn('expenses', 'discount_amount')) {
                    $table->decimal('discount_amount', 15, 2)->default(0)->after('vat_amount');
                }
                if (! Schema::hasColumn('expenses', 'image_path')) {
                    $table->string('image_path', 255)->nullable()->after('description');
                }
            });

            if (Schema::hasColumn('expenses', 'number')) {
                $shops = DB::table('expenses')->select('atelier_id')->distinct()->pluck('atelier_id');
                foreach ($shops as $atelierId) {
                    $rows = DB::table('expenses')
                        ->where(function ($q) use ($atelierId) {
                            if ($atelierId === null) {
                                $q->whereNull('atelier_id');
                            } else {
                                $q->where('atelier_id', $atelierId);
                            }
                        })
                        ->orderBy('id')
                        ->pluck('id');
                    $num = 1;
                    foreach ($rows as $id) {
                        DB::table('expenses')->where('id', $id)->whereNull('number')->update(['number' => $num]);
                        $num++;
                    }
                }
            }
        }

        if (! Schema::hasTable('expense_items')) {
            Schema::create('expense_items', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('expense_id');
                $table->string('title');
                $table->decimal('unit_price', 15, 2)->default(0);
                $table->decimal('quantity', 12, 3)->default(1);
                $table->string('unit_type', 16)->nullable();
                $table->decimal('total', 15, 2)->default(0);
                $table->string('vat_mode', 16)->default('none');
                $table->decimal('vat_percent', 5, 2)->nullable();
                $table->decimal('vat_amount', 15, 2)->default(0);
                $table->decimal('discount_amount', 15, 2)->default(0);
                $table->unsignedBigInteger('accounting_account_id')->nullable();
                $table->unsignedSmallInteger('sort_order')->default(0);
                $table->timestamps();
                $table->index('expense_id');
                $table->index('accounting_account_id');
            });
        }
    }

    public function down()
    {
        Schema::dropIfExists('expense_items');
    }
}
