<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Platform;
use App\Models\StoreProduct;
use Illuminate\Support\Str;

class UnifiedCartService
{
    public function __construct(
        private readonly CjDropshippingService $cjService,
        private readonly FeeCalculatorService $feeCalculator,
    ) {}

    public function getStoreQuantity(): int
    {
        return (int) collect(session('store_cart', []))->sum('quantity');
    }

    public function getOrderQuantity(): int
    {
        return (int) collect(session('order_cart', []))->sum('quantity');
    }

    public function getTotalQuantity(): int
    {
        return $this->getStoreQuantity() + $this->getOrderQuantity();
    }

    public function clearAll(): void
    {
        session()->forget(['store_cart', 'order_cart']);
    }

    public function resolveStoreVariant(StoreProduct $product, ?string $vid): ?array
    {
        $variants = $product->variants ?? [];
        if (empty($variants)) {
            return null;
        }

        if (filled($vid)) {
            foreach ($variants as $variant) {
                if (($variant['vid'] ?? null) === $vid) {
                    return $variant;
                }
            }
        }

        return $variants[0] ?? null;
    }

    /**
     * @return array{0: float, 1: ?string, 2: int}
     */
    public function resolveStorePricingDetails(StoreProduct $product, ?string $requestedVid): array
    {
        $variant = $this->resolveStoreVariant($product, $requestedVid);
        $unitPrice = (float) ($variant['retail_price'] ?? $product->retail_price);
        $vid = $variant['vid'] ?? $product->cj_vid;
        $weightGrams = (int) ($variant['weight_grams'] ?? $product->weight_grams ?: 500);

        return [$unitPrice, $vid, $weightGrams];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function hydrateStoreItems(): array
    {
        $rawCart = session('store_cart', []);
        if (! is_array($rawCart) || empty($rawCart)) {
            return [];
        }

        $productIds = collect($rawCart)
            ->pluck('store_product_id')
            ->filter()
            ->unique()
            ->values()
            ->all();

        $products = StoreProduct::where('is_active', true)
            ->whereIn('id', $productIds)
            ->get()
            ->keyBy('id');

        $hydrated = [];
        $validSessionCart = [];

        foreach ($rawCart as $key => $entry) {
            $productId = (int) ($entry['store_product_id'] ?? 0);
            /** @var StoreProduct|null $product */
            $product = $products->get($productId);
            if (! $product) {
                continue;
            }

            $requestedVid = $entry['vid'] ?? null;
            $variant = $this->resolveStoreVariant($product, $requestedVid);
            [$unitPrice, $vid, $weightGrams] = $this->resolveStorePricingDetails($product, $requestedVid);
            $quantity = max(1, min(100, (int) ($entry['quantity'] ?? 1)));

            $validSessionCart[$key] = [
                'store_product_id' => $product->id,
                'vid'              => $vid,
                'quantity'         => $quantity,
            ];

            $hydrated[] = [
                'key'          => (string) $key,
                'product'      => $product,
                'product_id'   => $product->id,
                'name'         => $product->name,
                'slug'         => $product->slug,
                'vid'          => $vid,
                'variant_name' => (string) ($variant['name'] ?? $variant['key'] ?? 'Standard'),
                'image'        => $variant['image'] ?? $product->display_image_url,
                'unit_price'   => round($unitPrice, 2),
                'quantity'     => $quantity,
                'subtotal'     => round($unitPrice * $quantity, 2),
                'weight_grams' => $weightGrams,
                'url'          => route('store.show', $product),
            ];
        }

        if (count($validSessionCart) !== count($rawCart)) {
            session(['store_cart' => $validSessionCart]);
        }

        return $hydrated;
    }

    /**
     * @param  array<int, array<string, mixed>>  $hydrated
     * @return array<int, array<string, mixed>>
     */
    public function serializeStoreItems(array $hydrated): array
    {
        return collect($hydrated)
            ->map(function (array $item) {
                unset($item['product'], $item['weight_grams']);

                return $item;
            })
            ->values()
            ->all();
    }

    /**
     * @return array{items: array<int, array<string, mixed>>, summary: array<string, mixed>}
     */
    public function hydrateOrderItems(): array
    {
        $rawCart = session('order_cart', []);
        if (! is_array($rawCart) || empty($rawCart)) {
            return $this->computeOrderItemsSummary([]);
        }

        try {
            return $this->computeOrderItemsSummary(array_values($rawCart));
        } catch (\Throwable) {
            return $this->computeOrderItemsSummary([]);
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $rawItems
     * @return array{items: array<int, array<string, mixed>>, summary: array<string, mixed>}
     */
    public function computeOrderItemsSummary(array $rawItems): array
    {
        if (empty($rawItems)) {
            return [
                'items'   => [],
                'summary' => [
                    'item_count'            => 0,
                    'store_count'           => 0,
                    'total_quantity'        => 0,
                    'requires_manual_quote' => false,
                    'subtotal'              => 0.0,
                    'tier_fee'              => 0.0,
                    'size_fee'              => 0.0,
                    'total_charged'         => 0.0,
                ],
            ];
        }

        $platformIds = collect($rawItems)->pluck('platform_id')->filter()->unique()->all();
        $platforms = Platform::whereIn('id', $platformIds)->get()->keyBy('id');

        $resolvedItems = [];
        $subtotal = 0.0;
        $tierFee = 0.0;
        $sizeFee = 0.0;
        $totalQuantity = 0;
        $requiresManualQuote = false;

        foreach ($rawItems as $item) {
            $price = round((float) $item['estimated_product_price'], 2);
            $qty = max(1, (int) $item['quantity']);
            $sizeTier = (string) $item['size_tier'];
            $breakdown = $this->feeCalculator->calculate($price, $sizeTier, $qty);

            $platform = isset($item['platform_id']) ? $platforms->get((int) $item['platform_id']) : null;
            $itemSubtotal = round($price * $qty, 2);
            $itemManualQuote = (bool) $breakdown['requires_manual_quote'];
            $itemTierFee = (float) $breakdown['tier_fee'];
            $itemSizeFee = (float) $breakdown['size_fee'];
            $itemTotal = $itemManualQuote ? 0.0 : (float) $breakdown['total_charged'];

            if ($itemManualQuote) {
                $requiresManualQuote = true;
            }

            $subtotal += $itemSubtotal;
            $tierFee += $itemTierFee;
            $sizeFee += $itemSizeFee;
            $totalQuantity += $qty;

            $resolvedItems[] = [
                'id'                      => $item['id'] ?? null,
                'platform_id'             => $platform?->id ?? ($item['platform_id'] ?? null),
                'platform_name'           => $platform?->name ?? 'Store',
                'platform_logo_url'       => $platform?->logo_url,
                'source_platform'         => Order::detectPlatform((string) $item['product_url']),
                'product_url'             => (string) $item['product_url'],
                'product_name'            => $item['product_name'] ?? null,
                'product_image_url'       => $item['product_image_url'] ?? null,
                'estimated_product_price' => $price,
                'quantity'                => $qty,
                'size_tier'               => $sizeTier,
                'shipping_method'         => $item['shipping_method'] ?? 'standard_air',
                'product_weight'          => isset($item['product_weight']) && $item['product_weight'] !== '' ? (float) $item['product_weight'] : null,
                'requires_manual_quote'   => $itemManualQuote,
                'subtotal'                => $itemSubtotal,
                'service_fee'             => $itemTierFee,
                'size_handling_fee'       => $itemSizeFee,
                'item_total'              => $itemTotal,
            ];
        }

        $subtotal = round($subtotal, 2);
        $tierFee = round($tierFee, 2);
        $sizeFee = round($sizeFee, 2);
        $storeCount = collect($resolvedItems)->pluck('platform_id')->filter()->unique()->count();

        return [
            'items'   => $resolvedItems,
            'summary' => [
                'item_count'            => count($resolvedItems),
                'store_count'           => max(1, $storeCount),
                'total_quantity'        => $totalQuantity,
                'requires_manual_quote' => $requiresManualQuote,
                'subtotal'              => $subtotal,
                'tier_fee'              => $requiresManualQuote ? 0.0 : $tierFee,
                'size_fee'              => $requiresManualQuote ? 0.0 : $sizeFee,
                'total_charged'         => $requiresManualQuote ? 0.0 : round($subtotal + $tierFee + $sizeFee, 2),
            ],
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $resolvedItems
     * @param  array<string, mixed>  $feeBreakdown
     */
    public function createCombinedCustomOrder(
        array $data,
        array $resolvedItems,
        array $feeBreakdown,
        string $status,
        ?string $stripeSessionId = null,
        ?string $stripePaymentIntent = null,
    ): Order {
        $first = $resolvedItems[0];
        $isMulti = count($resolvedItems) > 1;

        $uniquePlatforms = collect($resolvedItems)->pluck('platform_id')->filter()->unique();
        $uniqueSources = collect($resolvedItems)->pluck('source_platform')->unique();
        $uniqueShipping = collect($resolvedItems)->pluck('shipping_method')->filter()->unique();
        $severity = ['small' => 1, 'medium' => 2, 'large' => 3, 'oversized' => 4];
        $maxTier = collect($resolvedItems)
            ->sortByDesc(fn ($i) => $severity[$i['size_tier']] ?? 1)
            ->first()['size_tier'] ?? 'small';

        $firstLabel = $first['product_name'] ?: $first['product_url'];
        $extraCount = count($resolvedItems) - 1;
        $productName = $isMulti
            ? Str::limit($firstLabel, 140) . " (+{$extraCount} more " . Str::plural('item', $extraCount) . ')'
            : ($first['product_name'] ?? null);

        $totalWeight = collect($resolvedItems)->sum(fn ($i) => (float) ($i['product_weight'] ?? 0));

        $order = Order::create([
            'platform_id'              => $uniquePlatforms->count() === 1 ? $uniquePlatforms->first() : null,
            'order_number'             => Order::generateOrderNumber(),
            'product_url'              => $first['product_url'],
            'product_name'             => $productName,
            'product_image_url'        => $first['product_image_url'] ?? null,
            'source_platform'          => $uniqueSources->count() === 1 ? $uniqueSources->first() : 'other',
            'quantity'                 => $isMulti ? (int) $feeBreakdown['total_quantity'] : (int) $first['quantity'],
            'size_tier'                => $maxTier,
            'shipping_method'          => $uniqueShipping->count() === 1 ? $uniqueShipping->first() : 'Multiple',
            'product_weight'           => $isMulti ? ($totalWeight > 0 ? round($totalWeight, 2) : null) : $first['product_weight'],
            'estimated_product_price'  => $isMulti ? round((float) $feeBreakdown['subtotal'], 2) : $first['estimated_product_price'],
            'service_fee'              => $feeBreakdown['tier_fee'],
            'size_handling_fee'        => $feeBreakdown['size_fee'],
            'total_charged'            => $feeBreakdown['total_charged'],
            'customer_name'            => $data['customer_name'],
            'customer_email'           => $data['customer_email'],
            'customer_phone'           => $data['customer_phone'],
            'shipping_address'         => $data['shipping_address'],
            'customer_notes'           => $data['customer_notes'] ?? null,
            'status'                   => $status,
            'stripe_session_id'        => $stripeSessionId,
            'stripe_payment_intent_id' => $stripePaymentIntent,
        ]);

        foreach ($resolvedItems as $item) {
            $order->items()->create([
                'platform_id'             => $item['platform_id'],
                'source_platform'         => $item['source_platform'],
                'product_url'             => $item['product_url'],
                'product_name'            => $item['product_name'],
                'product_image_url'       => $item['product_image_url'],
                'quantity'                => $item['quantity'],
                'size_tier'               => $item['size_tier'],
                'shipping_method'         => $item['shipping_method'],
                'product_weight'          => $item['product_weight'],
                'estimated_product_price' => $item['estimated_product_price'],
                'service_fee'             => $item['service_fee'],
                'size_handling_fee'       => $item['size_handling_fee'],
                'subtotal'                => $item['subtotal'],
                'item_total'              => $item['item_total'],
                'requires_manual_quote'   => $item['requires_manual_quote'],
            ]);
        }

        $note = $isMulti
            ? 'Order created with ' . count($resolvedItems) . ' items across ' . $feeBreakdown['store_count'] . ' ' . Str::plural('store', $feeBreakdown['store_count'])
            : 'Order created';

        $order->statusHistory()->create([
            'status'     => $status,
            'note'       => $note,
            'changed_by' => null,
        ]);

        return $order;
    }

    /**
     * @return array<string, mixed>
     */
    public function buildUnifiedPayload(float $storeShippingCost = 0.0): array
    {
        $hydratedStore = $this->hydrateStoreItems();
        $storeSubtotal = round(collect($hydratedStore)->sum('subtotal'), 2);
        $storeTax = ! empty($hydratedStore) ? $this->cjService->calculateCartTaxAmount($hydratedStore) : 0.0;
        $orderCart = $this->hydrateOrderItems();

        $customPayable = ($orderCart['summary']['requires_manual_quote'] ?? false)
            ? 0.0
            : (float) ($orderCart['summary']['total_charged'] ?? 0.0);

        $storeTotal = ! empty($hydratedStore)
            ? round($storeSubtotal + max(0, $storeShippingCost) + $storeTax, 2)
            : 0.0;

        return [
            'cart_count'     => $this->getTotalQuantity(),
            'items'          => $this->serializeStoreItems($hydratedStore),
            'subtotal'       => $storeSubtotal,
            'tax_amount'     => $storeTax,
            'store_shipping' => round(max(0, $storeShippingCost), 2),
            'store_total'    => $storeTotal,
            'order_items'    => $orderCart['items'],
            'order_summary'  => $orderCart['summary'],
            'payable_total'  => round($storeTotal + $customPayable, 2),
            'has_store'      => ! empty($hydratedStore),
            'has_order'      => ! empty($orderCart['items']),
        ];
    }
}
