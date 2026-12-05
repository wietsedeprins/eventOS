<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sprint 5: product catalog and POS.
 *
 * Every row carries organization_id and uses composite foreign keys (organization_id, x_id),
 * so a product, price, terminal or sale can never point at another organization's data.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('points_of_sale', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('event_id');
            $table->string('name', 80);
            $table->string('type', 16);                 // bar | food | cashier | merch | other
            $table->string('location', 120)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['event_id', 'name']);
            $table->unique(['organization_id', 'id']);
            $table->foreign(['organization_id', 'event_id'])->references(['organization_id', 'id'])->on('events')->restrictOnDelete();
        });

        Schema::create('terminals', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('event_id');
            $table->unsignedBigInteger('point_of_sale_id');
            $table->string('name', 80);
            $table->string('status', 16)->default('active'); // active | disabled
            $table->unsignedInteger('last_sale_number')->default(0); // receipt numbering, under row lock
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();

            $table->unique(['point_of_sale_id', 'name']);
            $table->unique(['organization_id', 'id']);
            $table->foreign(['organization_id', 'event_id'])->references(['organization_id', 'id'])->on('events')->restrictOnDelete();
            $table->foreign(['organization_id', 'point_of_sale_id'])->references(['organization_id', 'id'])->on('points_of_sale')->restrictOnDelete();
        });

        // Staff assignments: to a whole point of sale (every terminal there) or to one terminal.
        Schema::create('terminal_assignments', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('event_id');
            $table->unsignedBigInteger('point_of_sale_id');
            $table->unsignedBigInteger('terminal_id')->nullable(); // null = all terminals of the point of sale
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('assigned_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('revoked_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['user_id', 'revoked_at']);
            $table->index(['point_of_sale_id', 'revoked_at']);
            $table->foreign(['organization_id', 'event_id'])->references(['organization_id', 'id'])->on('events')->restrictOnDelete();
            $table->foreign(['organization_id', 'point_of_sale_id'])->references(['organization_id', 'id'])->on('points_of_sale')->restrictOnDelete();
            $table->foreign(['organization_id', 'terminal_id'])->references(['organization_id', 'id'])->on('terminals')->restrictOnDelete();
        });

        Schema::create('product_categories', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('event_id');
            $table->string('name', 80);
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['event_id', 'name']);
            $table->unique(['organization_id', 'id']);
            $table->foreign(['organization_id', 'event_id'])->references(['organization_id', 'id'])->on('events')->restrictOnDelete();
        });

        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('event_id');
            $table->unsignedBigInteger('product_category_id')->nullable();
            $table->string('name', 120);
            $table->string('description', 500)->nullable();
            $table->string('sku', 64)->nullable();
            $table->string('vat_rate', 4);                    // '0' | '6' | '12' | '21'
            $table->unsignedInteger('deposit_amount')->default(0); // cents per unit, no VAT
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();

            $table->unique(['event_id', 'name']);
            $table->unique(['event_id', 'sku']);
            $table->unique(['organization_id', 'id']);
            $table->index(['event_id', 'is_active']);
            $table->foreign(['organization_id', 'event_id'])->references(['organization_id', 'id'])->on('events')->restrictOnDelete();
            $table->foreign(['organization_id', 'product_category_id'])->references(['organization_id', 'id'])->on('product_categories')->restrictOnDelete();
        });

        // Price history. A price is never edited: a new price closes the previous one
        // (valid_until) so every sale line points at the exact price it was sold for.
        Schema::create('product_prices', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('point_of_sale_id')->nullable(); // null = default price, else override for that point of sale
            $table->unsignedInteger('amount');                          // cents, VAT included
            $table->timestamp('valid_from', 6);
            $table->timestamp('valid_until', 6)->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at', 6)->useCurrent();

            $table->index(['product_id', 'point_of_sale_id', 'valid_until']);
            $table->unique(['organization_id', 'id']);
            $table->foreign(['organization_id', 'product_id'])->references(['organization_id', 'id'])->on('products')->restrictOnDelete();
            $table->foreign(['organization_id', 'point_of_sale_id'])->references(['organization_id', 'id'])->on('points_of_sale')->restrictOnDelete();
        });

        // Which products a point of sale sells.
        Schema::create('point_of_sale_products', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('point_of_sale_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();

            $table->unique(['point_of_sale_id', 'product_id']);
            $table->foreign(['organization_id', 'point_of_sale_id'])->references(['organization_id', 'id'])->on('points_of_sale')->cascadeOnDelete();
            $table->foreign(['organization_id', 'product_id'])->references(['organization_id', 'id'])->on('products')->cascadeOnDelete();
        });

        Schema::create('sales', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('event_id');
            $table->unsignedBigInteger('point_of_sale_id');
            $table->unsignedBigInteger('terminal_id');
            $table->unsignedInteger('number');              // receipt number per terminal
            $table->unsignedBigInteger('wallet_id');
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete(); // cashier
            $table->unsignedBigInteger('amount');           // gross, incl. VAT and deposits
            $table->unsignedBigInteger('vat_amount');
            $table->unsignedBigInteger('deposit_amount');
            $table->unsignedBigInteger('refunded_amount')->default(0);
            $table->char('currency', 3);
            $table->string('status', 24)->default('completed'); // completed | partially_refunded | refunded | cancelled
            $table->string('idempotency_key', 64);
            $table->char('request_hash', 64)->nullable();   // wallet + terminal + cart; detects a reused key with another request
            $table->unsignedBigInteger('journal_entry_id');
            $table->timestamps();

            $table->unique(['organization_id', 'idempotency_key']);
            $table->unique(['terminal_id', 'number']);
            $table->unique(['organization_id', 'id']);
            $table->index(['event_id', 'id']);
            $table->index(['point_of_sale_id', 'id']);
            $table->index(['wallet_id', 'id']);
            $table->index(['user_id', 'id']);
            $table->foreign(['organization_id', 'event_id'])->references(['organization_id', 'id'])->on('events')->restrictOnDelete();
            $table->foreign(['organization_id', 'point_of_sale_id'])->references(['organization_id', 'id'])->on('points_of_sale')->restrictOnDelete();
            $table->foreign(['organization_id', 'terminal_id'])->references(['organization_id', 'id'])->on('terminals')->restrictOnDelete();
            $table->foreign(['organization_id', 'wallet_id'])->references(['organization_id', 'id'])->on('wallets')->restrictOnDelete();
            $table->foreign(['organization_id', 'journal_entry_id'])->references(['organization_id', 'id'])->on('journal_entries')->restrictOnDelete();
        });

        Schema::create('sale_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('sale_id');
            $table->unsignedBigInteger('product_id')->nullable();       // null only for lines migrated from Sprint 4
            $table->unsignedBigInteger('product_price_id')->nullable(); // the exact price used
            $table->string('description', 120);              // snapshot of the product name
            $table->unsignedInteger('quantity');
            $table->unsignedInteger('unit_price');           // cents incl. VAT
            $table->string('vat_rate', 4);
            $table->unsignedInteger('deposit');              // per unit
            $table->unsignedBigInteger('line_total');        // quantity × (unit_price + deposit)
            $table->unsignedBigInteger('vat_amount');
            $table->unsignedInteger('refunded_quantity')->default(0);
            $table->timestamp('created_at')->useCurrent();

            $table->index(['sale_id']);
            $table->index(['product_id']);
            $table->foreign(['organization_id', 'sale_id'])->references(['organization_id', 'id'])->on('sales')->restrictOnDelete();
            $table->foreign(['organization_id', 'product_id'])->references(['organization_id', 'id'])->on('products')->restrictOnDelete();
            $table->foreign(['organization_id', 'product_price_id'])->references(['organization_id', 'id'])->on('product_prices')->restrictOnDelete();
        });

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement("ALTER TABLE points_of_sale ADD CONSTRAINT points_of_sale_type CHECK (type IN ('bar','food','cashier','merch','other'))");
            DB::statement("ALTER TABLE products ADD CONSTRAINT products_vat_rate CHECK (vat_rate IN ('0','6','12','21'))");
            DB::statement('ALTER TABLE product_prices ADD CONSTRAINT product_prices_window CHECK (valid_until IS NULL OR valid_until >= valid_from)');
            DB::statement('ALTER TABLE sales ADD CONSTRAINT sales_amounts CHECK (amount > 0 AND refunded_amount <= amount)');
            DB::statement('ALTER TABLE sale_items ADD CONSTRAINT sale_items_quantities CHECK (quantity > 0 AND refunded_quantity <= quantity)');
        }
    }

    public function down(): void
    {
        foreach (['sale_items', 'sales', 'point_of_sale_products', 'product_prices', 'products', 'product_categories', 'terminal_assignments', 'terminals', 'points_of_sale'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
