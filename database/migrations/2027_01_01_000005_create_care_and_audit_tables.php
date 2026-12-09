<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('service_types', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->string('name');
            $t->timestamps();
        });
        // header: only created when "service required = yes" on a sale line
        Schema::create('services', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('branch_id')->nullable();
            $t->foreignId('sale_id')->constrained();
            $t->foreignId('sale_line_id')->constrained()->cascadeOnDelete();
            $t->foreignId('customer_id')->nullable()->constrained();
            $t->foreignId('variation_id')->constrained();
            $t->foreignId('service_type_id')->nullable()->constrained('service_types');
            $t->string('serial_no', 100)->nullable()->index();
            $t->date('starts_on');
            $t->unsignedInteger('duration_value');
            $t->enum('duration_unit', ['days', 'months'])->default('days');
            $t->date('expires_on');
            $t->decimal('charge', 16, 2)->default(0);   // 0 = free
            $t->string('status', 20)->default('active'); // pending, active, completed, expired, cancelled
            $t->unsignedInteger('remind_days_before')->default(7);
            $t->timestamps();
            $t->unique(['sale_line_id', 'serial_no']);
            $t->index(['status', 'expires_on']);
        });
        Schema::create('service_details', function (Blueprint $t) {
            $t->id();
            $t->foreignId('service_id')->constrained()->cascadeOnDelete();
            $t->text('description')->nullable();
            $t->text('terms')->nullable();
        });
        Schema::create('service_histories', function (Blueprint $t) {
            $t->id();
            $t->foreignId('service_id')->constrained()->cascadeOnDelete();
            $t->string('event', 30);        // created, status_changed, renewed, note
            $t->string('from_status', 20)->nullable();
            $t->string('to_status', 20)->nullable();
            $t->text('note')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->timestamps();
        });
        Schema::create('service_reminders', function (Blueprint $t) {
            $t->id();
            $t->foreignId('service_id')->constrained()->cascadeOnDelete();
            $t->date('remind_on');
            $t->string('channel', 10)->default('sms');
            $t->string('state', 10)->default('queued'); // queued, sent, failed
            $t->unsignedTinyInteger('attempts')->default(0);
            $t->timestamp('sent_at')->nullable();
            $t->timestamps();
            $t->unique(['service_id', 'remind_on', 'channel']);
        });

        Schema::create('audit_logs', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('business_id')->nullable()->index();
            $t->unsignedBigInteger('branch_id')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('action', 20);
            $t->string('module', 40);
            $t->unsignedBigInteger('record_id')->nullable();
            $t->json('old_values')->nullable();
            $t->json('new_values')->nullable();
            $t->string('ip', 45)->nullable();
            $t->string('user_agent')->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->index(['module', 'record_id']);
        });
        Schema::create('sync_logs', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('business_id')->index();
            $t->string('client_uuid', 40);
            $t->string('outcome', 20);   // created, duplicate, conflict
            $t->unsignedBigInteger('sale_id')->nullable();
            $t->text('detail')->nullable();
            $t->timestamps();
        });
    }
};
