<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('emi_plans', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->string('doc_type', 10);                 // sale | purchase
            $t->unsignedBigInteger('doc_id');
            $t->string('party_type', 10);
            $t->unsignedBigInteger('party_id');
            $t->string('plan_no', 40);
            $t->decimal('principal', 16, 2);
            $t->decimal('annual_rate', 7, 3)->default(0);
            $t->string('rate_type', 10)->default('flat');   // flat | reducing
            $t->unsignedSmallInteger('periods');
            $t->unsignedTinyInteger('interval_months')->default(1);
            $t->date('first_due');
            $t->decimal('total_interest', 16, 2)->default(0);
            $t->decimal('total_payable', 16, 2);
            $t->foreignId('bank_account_id')->constrained('accounts'); // bank/cash chosen at sale or purchase time
            $t->string('status', 12)->default('active');    // active | completed | cancelled
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
            $t->unique(['business_id', 'plan_no']);
            $t->unique(['doc_type', 'doc_id']);             // one plan per invoice
        });
        Schema::create('emi_installments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('emi_plan_id')->constrained()->cascadeOnDelete();
            $t->unsignedSmallInteger('no');
            $t->date('due_date');
            $t->decimal('principal_part', 16, 2);
            $t->decimal('interest_part', 16, 2);
            $t->decimal('amount', 16, 2);
            $t->decimal('paid_principal', 16, 2)->default(0);
            $t->decimal('paid_interest', 16, 2)->default(0);
            $t->date('paid_on')->nullable();
            $t->string('status', 10)->default('due');       // due | partial | paid
            $t->timestamps();
            $t->unique(['emi_plan_id', 'no']);
            $t->index(['status', 'due_date']);
        });
        Schema::create('emi_payments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('emi_installment_id')->constrained()->cascadeOnDelete();
            $t->foreignId('account_id')->constrained('accounts');
            $t->decimal('principal', 16, 2);
            $t->decimal('interest', 16, 2);
            $t->date('paid_on');
            $t->string('reference')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
        });
    }
};
