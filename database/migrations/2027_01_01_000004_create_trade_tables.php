<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        foreach (['customers', 'suppliers'] as $table) {
            Schema::create($table, function (Blueprint $t) {
                $t->id();
                $t->foreignId('business_id')->constrained()->cascadeOnDelete();
                $t->string('name');
                $t->string('phone', 30)->nullable()->index();
                $t->string('email')->nullable();
                $t->text('address')->nullable();
                $t->boolean('is_active')->default(true);
                $t->softDeletes();
                $t->timestamps();
            });
        }

        // customer_advance (liability) or supplier_advance (asset) - one table, party_type decides
        Schema::create('advances', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('branch_id')->nullable();
            $t->string('party_type', 10);
            $t->unsignedBigInteger('party_id');
            $t->string('receipt_no', 40);
            $t->date('paid_on');
            $t->foreignId('cash_account_id')->constrained('accounts');
            $t->string('method', 30)->default('cash');
            $t->decimal('amount', 16, 2);
            $t->decimal('used', 16, 2)->default(0);
            $t->decimal('refunded', 16, 2)->default(0);
            $t->string('status', 20)->default('open'); // open | exhausted | cancelled
            $t->string('note')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
            $t->unique(['business_id', 'receipt_no']);
            $t->index(['party_type', 'party_id']);
        });
        Schema::create('advance_applications', function (Blueprint $t) {
            $t->id();
            $t->foreignId('advance_id')->constrained();
            $t->string('target_type', 20);        // sale | purchase | refund
            $t->unsignedBigInteger('target_id')->nullable();
            $t->decimal('amount', 16, 2);
            $t->timestamp('voided_at')->nullable();
            $t->timestamps();
        });

        foreach (['purchases' => 'supplier_id', 'sales' => 'customer_id'] as $table => $partyCol) {
            Schema::create($table, function (Blueprint $t) use ($partyCol, $table) {
                $t->id();
                $t->foreignId('business_id')->constrained()->cascadeOnDelete();
                $t->foreignId('branch_id')->constrained();
                $t->foreignId('warehouse_id')->constrained();
                $t->unsignedBigInteger($partyCol)->nullable();
                $t->string('doc_no', 40);
                $t->date('doc_date');
                $t->string('client_uuid', 40)->nullable(); // offline POS idempotency
                $t->decimal('gross', 16, 2)->default(0);
                $t->decimal('discount', 16, 2)->default(0);
                $t->decimal('tax', 16, 2)->default(0);
                $t->decimal('net_total', 16, 2)->default(0);
                $t->decimal('settled', 16, 2)->default(0);   // cash/bank/advance already applied
                $t->decimal('returned', 16, 2)->default(0);
                $t->decimal('balance_due', 16, 2)->default(0);
                $t->decimal('cost_total', 16, 2)->default(0);
                $t->string('status', 20)->default('draft');
                $t->string('cancel_reason')->nullable();
                $t->unsignedBigInteger('created_by')->nullable();
                $t->unsignedBigInteger('approved_by')->nullable();
                $t->timestamp('approved_at')->nullable();
                $t->string('note')->nullable();
                $t->softDeletes();
                $t->timestamps();
                $t->unique(['business_id', 'doc_no']);
                $t->unique(['business_id', 'client_uuid']);
                $t->index(['doc_date', 'status']);
            });
        }
        foreach (['purchase_lines' => 'purchase_id', 'sale_lines' => 'sale_id'] as $table => $fk) {
            Schema::create($table, function (Blueprint $t) use ($fk, $table) {
                $t->id();
                $t->foreignId($fk)->constrained(str_replace('_lines', 's', $table))->cascadeOnDelete();
                $t->foreignId('variation_id')->constrained();
                $t->decimal('qty', 16, 3);
                $t->decimal('unit_price', 16, 4);
                $t->decimal('line_discount', 16, 2)->default(0);
                $t->decimal('tax_rate', 6, 2)->default(0);
                $t->decimal('line_total', 16, 2);
                $t->decimal('unit_cost', 16, 4)->default(0);   // sale: cost at time of sale; purchase: landed cost
                $t->decimal('returned_qty', 16, 3)->default(0);
                if ($table === 'sale_lines') {
                    $t->string('serials')->nullable();
                }
            });
        }
        // document payments (split payments, history)
        Schema::create('doc_payments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->string('doc_type', 20);   // sale | purchase
            $t->unsignedBigInteger('doc_id');
            $t->foreignId('account_id')->constrained('accounts');
            $t->string('method', 30);
            $t->decimal('amount', 16, 2);
            $t->date('paid_on');
            $t->string('reference')->nullable();
            $t->timestamp('voided_at')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
            $t->index(['doc_type', 'doc_id']);
        });

        foreach (['sale_returns' => ['sale_id', 'sales'], 'purchase_returns' => ['purchase_id', 'purchases']] as $table => [$fk, $parent]) {
            Schema::create($table, function (Blueprint $t) use ($fk, $parent) {
                $t->id();
                $t->foreignId('business_id')->constrained()->cascadeOnDelete();
                $t->foreignId($fk)->constrained($parent);
                $t->string('doc_no', 40);
                $t->date('doc_date');
                $t->string('reason')->nullable();
                $t->decimal('total', 16, 2)->default(0);
                $t->decimal('refunded_cash', 16, 2)->default(0);
                $t->unsignedBigInteger('refund_account_id')->nullable();
                $t->string('status', 20)->default('pending');
                $t->unsignedBigInteger('created_by')->nullable();
                $t->timestamps();
                $t->unique(['business_id', 'doc_no']);
            });
        }
        Schema::create('sale_return_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('sale_return_id')->constrained()->cascadeOnDelete();
            $t->foreignId('sale_line_id')->constrained();
            $t->decimal('qty', 16, 3);
            $t->decimal('amount', 16, 2);
            $t->boolean('restock')->default(true);
        });
        Schema::create('purchase_return_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('purchase_return_id')->constrained()->cascadeOnDelete();
            $t->foreignId('purchase_line_id')->constrained();
            $t->decimal('qty', 16, 3);
            $t->decimal('amount', 16, 2);
        });
    }
};
