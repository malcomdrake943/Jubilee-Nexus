<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
            $table->foreignId('platform_id')->nullable()->constrained('platforms')->nullOnDelete();
            $table->string('source_platform')->default('other');
            $table->text('product_url');
            $table->string('product_name')->nullable();
            $table->text('product_image_url')->nullable();
            $table->unsignedInteger('quantity')->default(1);
            $table->string('size_tier')->default('small');
            $table->string('shipping_method')->nullable();
            $table->decimal('product_weight', 8, 2)->nullable();
            $table->decimal('estimated_product_price', 10, 2);
            $table->decimal('service_fee', 10, 2)->default(0);
            $table->decimal('size_handling_fee', 10, 2)->default(0);
            $table->decimal('subtotal', 10, 2)->default(0);
            $table->decimal('item_total', 10, 2)->default(0);
            $table->boolean('requires_manual_quote')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_items');
    }
};
