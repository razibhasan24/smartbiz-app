<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('account_groups', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->string('name');
            $t->enum('type', ['asset', 'liability', 'equity', 'income', 'expense']);
            $t->timestamps();
        });
        Schema::create('accounts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->foreignId('group_id')->constrained('account_groups');
            $t->string('code', 20)->nullable();
            $t->string('name');
            $t->enum('type', ['asset', 'liability', 'equity', 'income', 'expense']);
            $t->boolean('is_cash_or_bank')->default(false);
            $t->boolean('is_system')->default(false);
            $t->timestamps();
        });
        // role -> real account, per business. Nothing in code refers to an account id.
        Schema::create('account_mappings', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->string('map_key', 60);
            $t->foreignId('account_id')->constrained('accounts');
            $t->unique(['business_id', 'map_key']);
        });
        Schema::create('journal_entries', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('branch_id')->nullable()->index();
            $t->string('entry_no', 40);
            $t->string('kind', 20)->default('journal'); // journal, payment, receipt, contra, opening
            $t->date('entry_date');
            $t->string('source_type', 40);
            $t->unsignedBigInteger('source_id');
            $t->string('source_tag', 40)->default('main');
            $t->string('dedupe_key', 150);
            $t->decimal('total', 16, 2);
            $t->string('narration')->nullable();
            $t->unsignedBigInteger('reverses_id')->nullable();
            $t->timestamp('reversed_at')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
            $t->unique(['business_id', 'entry_no']);
            $t->unique(['business_id', 'dedupe_key']);
            $t->index(['source_type', 'source_id']);
        });
        Schema::create('journal_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('journal_entry_id')->constrained()->cascadeOnDelete();
            $t->foreignId('account_id')->constrained();
            $t->unsignedBigInteger('party_id')->nullable();
            $t->string('party_type', 20)->nullable(); // customer | supplier
            $t->decimal('debit', 16, 2)->default(0);
            $t->decimal('credit', 16, 2)->default(0);
            $t->string('memo')->nullable();
            $t->index(['account_id']);
            $t->index(['party_type', 'party_id']);
        });
    }
};
