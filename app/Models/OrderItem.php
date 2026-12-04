<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderItem extends Model
{
    protected $fillable = [
        'order_id',
        'platform_id',
        'source_platform',
        'product_url',
        'product_name',
        'product_image_url',
        'quantity',
        'size_tier',
        'shipping_method',
        'product_weight',
        'estimated_product_price',
        'service_fee',
        'size_handling_fee',
        'subtotal',
        'item_total',
        'requires_manual_quote',
    ];

    protected $casts = [
        'quantity'                => 'integer',
        'product_weight'          => 'decimal:2',
        'estimated_product_price' => 'decimal:2',
        'service_fee'             => 'decimal:2',
        'size_handling_fee'       => 'decimal:2',
        'subtotal'                => 'decimal:2',
        'item_total'              => 'decimal:2',
        'requires_manual_quote'   => 'boolean',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function platform(): BelongsTo
    {
        return $this->belongsTo(Platform::class);
    }
}
