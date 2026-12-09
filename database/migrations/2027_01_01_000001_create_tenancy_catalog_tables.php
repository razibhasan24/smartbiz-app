<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('businesses', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('currency', 8)->default('BDT');
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        Schema::create('branches', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->string('name');
            $t->string('code', 20);
            $t->string('phone', 30)->nullable();
            $t->text('address')->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->unique(['business_id', 'code']);
        });
        Schema::create('warehouses', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $t->string('name');
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        Schema::create('pos_terminals', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $t->foreignId('warehouse_id')->constrained();
            $t->string('name');
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        Schema::table('users', function (Blueprint $t) {
            $t->foreignId('business_id')->nullable()->after('id')->constrained()->nullOnDelete();
            $t->foreignId('branch_id')->nullable()->after('business_id')->constrained()->nullOnDelete();
        });
        Schema::create('settings', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->string('key', 100);
            $t->text('value')->nullable();
            $t->unique(['business_id', 'key']);
        });

        Schema::create('categories', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->foreignId('parent_id')->nullable()->constrained('categories')->nullOnDelete();
            $t->string('name');
            $t->timestamps();
        });
        Schema::create('brands', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->string('name');
            $t->timestamps();
        });
        Schema::create('units', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->string('name');
            $t->string('short_name', 12);
            $t->timestamps();
        });
        Schema::create('products', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->foreignId('category_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('brand_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('unit_id')->constrained();
            $t->string('name');
            $t->string('image_path')->nullable();
            $t->decimal('tax_rate', 6, 2)->default(0);
            $t->boolean('tracks_stock')->default(true);
            $t->boolean('is_active')->default(true);
            // default service configuration, overridable on each sale line
            $t->boolean('service_default')->default(false);
            $t->unsignedInteger('service_default_days')->nullable();
            $t->foreignId('service_type_id')->nullable();
            $t->text('service_default_terms')->nullable();
            $t->softDeletes();
            $t->timestamps();
        });
        // a product always has at least one variation row (the "default" one)
        Schema::create('variations', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->foreignId('product_id')->constrained()->cascadeOnDelete();
            $t->string('label')->default('Default');   // e.g. "Red / XL"
            $t->string('sku', 60);
            $t->decimal('cost_price', 16, 4)->default(0);
            $t->decimal('retail_price', 16, 4)->default(0);
            $t->decimal('wholesale_price', 16, 4)->default(0);
            $t->decimal('reorder_level', 14, 3)->default(0);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->unique(['business_id', 'sku']);
        });
        Schema::create('barcodes', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained()->cascadeOnDelete();
            $t->foreignId('variation_id')->constrained()->cascadeOnDelete();
            $t->string('code', 80);
            $t->unique(['business_id', 'code']);
        });
    }
};
