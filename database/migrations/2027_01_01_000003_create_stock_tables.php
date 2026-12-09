<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // quantity AND moving-average cost are both held per warehouse
        Schema::create('stock_balances', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->foreignId('warehouse_id')->constrained();
            $t->foreignId('variation_id')->constrained();
            $t->decimal('qty', 16, 3)->default(0);
            $t->decimal('avg_cost', 16, 4)->default(0);
            $t->timestamps();
            $t->unique(['warehouse_id', 'variation_id']);
        });
        Schema::create('stock_movements', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->foreignId('warehouse_id')->constrained();
            $t->foreignId('variation_id')->constrained();
            $t->string('kind', 20);
            $t->date('moved_on');
            $t->decimal('qty_in', 16, 3)->default(0);
            $t->decimal('qty_out', 16, 3)->default(0);
            $t->decimal('unit_cost', 16, 4)->default(0);
            $t->decimal('value', 16, 2)->default(0);
            $t->decimal('balance_after', 16, 3)->default(0);
            $t->string('source_type', 40);
            $t->unsignedBigInteger('source_id');
            $t->string('source_no', 40)->nullable();
            $t->boolean('is_reversal')->default(false);
            $t->timestamp('reversed_at')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
            $t->index(['source_type', 'source_id']);
            $t->index(['warehouse_id', 'variation_id', 'moved_on']);
        });
        Schema::create('opening_stocks', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->foreignId('warehouse_id')->constrained();
            $t->string('doc_no', 40);
            $t->date('as_of');
            $t->string('status', 20)->default('pending');
            $t->decimal('total_value', 16, 2)->default(0);
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('approved_by')->nullable();
            $t->timestamp('approved_at')->nullable();
            $t->timestamps();
            $t->unique(['business_id', 'doc_no']);
            // one approved opening document per warehouse
            $t->string('posted_flag', 40)->nullable()->unique();
        });
        Schema::create('opening_stock_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('opening_stock_id')->constrained()->cascadeOnDelete();
            $t->foreignId('variation_id')->constrained();
            $t->decimal('qty', 16, 3);
            $t->decimal('unit_cost', 16, 4);
        });
    }
};
