<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('stock_adjustments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->foreignId('warehouse_id')->constrained();
            $t->string('doc_no', 40);
            $t->date('doc_date');
            $t->string('type', 12);            // adjustment | damage
            $t->string('reason')->nullable();
            $t->decimal('net_value', 16, 2)->default(0);  // + gain / - loss
            $t->string('status', 20)->default('approved');
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
            $t->unique(['business_id', 'doc_no']);
        });
        Schema::create('stock_adjustment_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('stock_adjustment_id')->constrained()->cascadeOnDelete();
            $t->foreignId('variation_id')->constrained();
            $t->decimal('qty_change', 16, 3);   // signed
            $t->decimal('unit_cost', 16, 4);
        });
        Schema::create('stock_transfers', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('from_warehouse_id');
            $t->unsignedBigInteger('to_warehouse_id');
            $t->string('doc_no', 40);
            $t->date('doc_date');
            $t->string('status', 20)->default('approved');
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
            $t->unique(['business_id', 'doc_no']);
        });
        Schema::create('stock_transfer_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('stock_transfer_id')->constrained()->cascadeOnDelete();
            $t->foreignId('variation_id')->constrained();
            $t->decimal('qty', 16, 3);
        });
        Schema::create('bank_reconciliations', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->foreignId('account_id')->constrained('accounts');
            $t->date('statement_date');
            $t->decimal('statement_balance', 16, 2);
            $t->decimal('book_balance', 16, 2);
            $t->decimal('difference', 16, 2);
            $t->timestamps();
        });
        Schema::table('journal_lines', function (Blueprint $t) {
            $t->boolean('reconciled')->default(false);
        });
        Schema::create('held_carts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('user_id');
            $t->string('label')->nullable();
            $t->json('cart');
            $t->timestamps();
        });
        Schema::create('print_logs', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('business_id')->index();
            $t->string('doc_type', 30);
            $t->unsignedBigInteger('doc_id');
            $t->unsignedBigInteger('user_id')->nullable();
            $t->boolean('is_duplicate')->default(false);
            $t->unsignedSmallInteger('width_mm')->default(80);
            $t->timestamp('created_at')->useCurrent();
        });
        Schema::create('sms_settings', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->string('provider', 30)->default('generic_http');
            $t->string('endpoint')->nullable();
            $t->text('api_key')->nullable();
            $t->string('sender_id', 30)->nullable();
            $t->boolean('enabled')->default(false);
            $t->timestamps();
        });
        Schema::create('sms_templates', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->string('event', 40);   // sale_invoice, payment_receipt, due_reminder, service_expiry, purchase_payment
            $t->text('body');          // {customer} {doc_no} {amount} {due} {date}
            $t->unique(['business_id', 'event']);
        });
        Schema::create('sms_logs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->string('event', 40);
            $t->string('phone', 30);
            $t->text('body');
            $t->string('state', 10)->default('queued'); // queued, sent, failed
            $t->unsignedTinyInteger('attempts')->default(0);
            $t->text('error')->nullable();
            $t->timestamp('sent_at')->nullable();
            $t->timestamps();
            $t->index(['state', 'attempts']);
        });
    }
};
