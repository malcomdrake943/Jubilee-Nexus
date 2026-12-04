<?php

namespace Tests\Feature;

use App\Models\DeliveryOption;
use App\Models\FeeRule;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Platform;
use App\Models\Setting;
use App\Models\SizeFeeRule;
use App\Models\StoreProduct;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class UnifiedCartTest extends TestCase
{
    use RefreshDatabase;

    private Platform $amazon;

    private Platform $ebay;

    private StoreProduct $storeProduct;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Notification::fake();

        FeeRule::firstOrCreate(
            ['min_price' => 0, 'max_price' => null],
            ['fee_type' => 'percentage', 'fee_value' => 10, 'sort_order' => 1]
        );

        SizeFeeRule::firstOrCreate(['size_tier' => 'small'], ['flat_fee' => 0, 'requires_manual_quote' => false]);
        SizeFeeRule::firstOrCreate(['size_tier' => 'medium'], ['flat_fee' => 5, 'requires_manual_quote' => false]);
        SizeFeeRule::firstOrCreate(['size_tier' => 'large'], ['flat_fee' => 12, 'requires_manual_quote' => false]);
        SizeFeeRule::firstOrCreate(['size_tier' => 'oversized'], ['flat_fee' => 0, 'requires_manual_quote' => true]);

        DeliveryOption::create(['name' => 'Standard Air', 'duration' => '7-14', 'price' => 0, 'is_active' => true]);

        $this->amazon = Platform::create(['name' => 'Amazon', 'url' => 'https://amazon.com', 'logo' => 'platforms/amazon.png', 'is_active' => true]);
        $this->ebay = Platform::create(['name' => 'eBay', 'url' => 'https://ebay.com', 'logo' => 'platforms/ebay.png', 'is_active' => true]);

        $this->storeProduct = StoreProduct::create([
            'cj_pid'        => 'PID-UNIFIED-1',
            'cj_vid'        => 'VID-UNIFIED-1',
            'name'          => 'Jubilee Pro Backpack',
            'category_name' => 'Bags',
            'cj_cost_price' => 18.00,
            'retail_price'  => 30.00,
            'is_active'     => true,
        ]);
    }

    public function test_unified_cart_combines_store_and_custom_url_items_and_renders_shared_cart_and_navbar(): void
    {
        // Add Store product qty 2 -> total nav count = 2
        $this->postJson(route('store.cart.add'), [
            'store_product_id' => $this->storeProduct->id,
            'vid'              => 'VID-UNIFIED-1',
            'quantity'         => 2,
        ])->assertOk()
            ->assertJsonPath('cart_count', 2);

        // Add Amazon custom URL item qty 1 -> total nav count = 3
        $this->postJson(route('order.cart.add'), [
            'platform_id'             => $this->amazon->id,
            'product_url'             => 'https://amazon.com/dp/UNIFIED1',
            'product_name'            => 'Amazon Smart Plug',
            'estimated_product_price' => 100.00,
            'size_tier'               => 'small',
            'shipping_method'         => 'Standard Air',
            'quantity'                => 1,
        ])->assertOk()
            ->assertJsonPath('cart_count', 3)
            ->assertJsonPath('summary.item_count', 1);

        // Add eBay custom URL item qty 1 -> total nav count = 4
        $this->postJson(route('order.cart.add'), [
            'platform_id'             => $this->ebay->id,
            'product_url'             => 'https://ebay.com/itm/UNIFIED2',
            'product_name'            => 'eBay Camera Lens',
            'estimated_product_price' => 50.00,
            'size_tier'               => 'medium',
            'shipping_method'         => 'Standard Air',
            'quantity'                => 1,
        ])->assertOk()
            ->assertJsonPath('cart_count', 4)
            ->assertJsonPath('summary.store_count', 2);

        // Both /store/cart and /cart alias show all 3 items and single navbar badge
        foreach ([route('store.cart'), route('cart')] as $cartUrl) {
            $this->get($cartUrl)
                ->assertOk()
                ->assertSee('Jubilee Pro Backpack')
                ->assertSee('Amazon Smart Plug')
                ->assertSee('eBay Camera Lens')
                ->assertSee('id="nav-cart-count"', false)
                ->assertDontSee('id="nav-order-cart-count"', false);
        }

        // Clearing cart clears both store_cart and order_cart
        $this->postJson(route('store.cart.clear'))
            ->assertOk()
            ->assertJsonPath('cart_count', 0);

        $this->assertEmpty(session('store_cart'));
        $this->assertEmpty(session('order_cart'));
    }

    public function test_unified_cart_card_checkout_processes_store_and_multi_store_custom_items_together(): void
    {
        Setting::set('cj_api_key', 'CJUser@api@unified');

        Http::fake([
            '*/authentication/getAccessToken' => Http::response([
                'code'   => 200,
                'result' => true,
                'data'   => [
                    'accessToken'           => 'cj-token-unified',
                    'accessTokenExpiryDate' => now()->addDays(15)->toIso8601String(),
                ],
            ], 200),
            '*/logistic/freightCalculate' => Http::response([
                'code'   => 200,
                'result' => true,
                'data'   => [
                    [
                        'logisticName'  => 'CJPacket Ordinary',
                        'logisticPrice' => 5.00,
                        'logisticAging' => '7-12 Days',
                    ],
                ],
            ], 200),
            '*/shopping/order/createOrderV2' => Http::response([
                'code'   => 200,
                'result' => true,
                'data'   => [
                    'orderId' => 'CJ-UNIFIED-ORD-01',
                ],
            ], 200),
        ]);

        // Store item: $30.00 + $5.00 shipping = $35.00
        $this->postJson(route('store.cart.add'), [
            'store_product_id' => $this->storeProduct->id,
            'vid'              => 'VID-UNIFIED-1',
            'quantity'         => 1,
        ])->assertOk();

        // Amazon item: $100 + $10 fee = $110.00
        $this->postJson(route('order.cart.add'), [
            'platform_id'             => $this->amazon->id,
            'product_url'             => 'https://amazon.com/dp/MIX1',
            'product_name'            => 'Kindle Paperwhite',
            'estimated_product_price' => 100.00,
            'size_tier'               => 'small',
            'shipping_method'         => 'Standard Air',
            'quantity'                => 1,
        ])->assertOk();

        // eBay item: $50 + $5 tier fee + $5 medium fee = $60.00
        $this->postJson(route('order.cart.add'), [
            'platform_id'             => $this->ebay->id,
            'product_url'             => 'https://ebay.com/itm/MIX2',
            'product_name'            => 'Retro Game Console',
            'estimated_product_price' => 50.00,
            'size_tier'               => 'medium',
            'shipping_method'         => 'Standard Air',
            'quantity'                => 1,
        ])->assertOk();

        $response = $this->postJson(route('store.cart.checkout.card'), [
            'payment_method_id' => 'pm_mock_unified',
            'logistic_name'     => 'CJPacket Ordinary',
            'shipping_cost'     => 5.00,
            'customer_name'     => 'Alex Unified',
            'customer_email'    => 'alex@example.com',
            'customer_phone'    => '+15551112222',
            'shipping_address'  => [
                'line1'       => '500 Unified Way',
                'city'        => 'Austin',
                'state'       => 'TX',
                'postal_code' => '78701',
                'country'     => 'United States',
            ],
        ]);

        $response->assertOk()->assertJson(['success' => true]);

        // Both orders created and share the payment ref; payments have unique intent IDs
        $this->assertSame(2, Order::count());
        $this->assertSame(2, Payment::count());

        $storeOrder = Order::where('cj_order_id', 'CJ-UNIFIED-ORD-01')->first();
        $this->assertNotNull($storeOrder);
        $this->assertSame('purchased', $storeOrder->status);
        $this->assertEquals(35.00, (float) $storeOrder->total_charged);

        $customOrder = Order::with('items.platform')
            ->whereNull('cj_order_id')
            ->first();
        $this->assertNotNull($customOrder);
        $this->assertSame('pending', $customOrder->status);
        $this->assertEquals(170.00, (float) $customOrder->total_charged);
        $this->assertCount(2, $customOrder->items);

        $this->assertSame($storeOrder->stripe_payment_intent_id, $customOrder->stripe_payment_intent_id);
        $this->assertEmpty(session('store_cart'));
        $this->assertEmpty(session('order_cart'));

        $this->get($response->json('redirect'))
            ->assertOk()
            ->assertSee($storeOrder->order_number)
            ->assertSee($customOrder->order_number)
            ->assertSee('2 items across 2 stores')
            ->assertSee('$205.00');
    }

    public function test_unified_cart_mobile_money_with_oversized_quote_and_quote_only_checkout(): void
    {
        // Case 1: Store item ($30) + Oversized custom URL item via Mobile Money
        $this->postJson(route('store.cart.add'), [
            'store_product_id' => $this->storeProduct->id,
            'vid'              => 'VID-UNIFIED-1',
            'quantity'         => 1,
        ])->assertOk();

        $this->postJson(route('order.cart.add'), [
            'platform_id'             => $this->amazon->id,
            'product_url'             => 'https://amazon.com/dp/HEAVY1',
            'product_name'            => 'Commercial Treadmill',
            'estimated_product_price' => 450.00,
            'size_tier'               => 'oversized',
            'shipping_method'         => 'Standard Air',
            'quantity'                => 1,
        ])->assertOk()
            ->assertJsonPath('summary.requires_manual_quote', true);

        $mixedRes = $this->postJson(route('store.cart.checkout.mobile-money'), [
            'logistic_name'    => 'CJPacket Ordinary',
            'shipping_cost'    => 0,
            'customer_name'    => 'Pat Mixed',
            'customer_email'   => 'pat@example.com',
            'customer_phone'   => '+231555999000',
            'shipping_address' => [
                'line1'       => '20 Market St',
                'city'        => 'Monrovia',
                'postal_code' => '1000',
                'country'     => 'Liberia',
            ],
        ])->assertOk()->assertJson(['success' => true]);

        $this->assertSame(2, Order::count());
        $paidStoreOrder = Order::where('customer_email', 'pat@example.com')
            ->where('status', '!=', 'under_review')
            ->first();
        $quoteCustomOrder = Order::where('customer_email', 'pat@example.com')
            ->where('status', 'under_review')
            ->first();

        $this->assertNotNull($paidStoreOrder);
        $this->assertEquals(30.00, (float) $paidStoreOrder->total_charged);
        $this->assertNotNull($quoteCustomOrder);
        $this->assertSame('oversized', $quoteCustomOrder->size_tier);
        $this->assertTrue((bool) $quoteCustomOrder->items->first()->requires_manual_quote);
        $this->assertEquals(0.00, (float) $quoteCustomOrder->total_charged);

        $this->get($mixedRes->json('redirect'))
            ->assertOk()
            ->assertSee('Manual Quote Item Included')
            ->assertSee('$30.00');

        // Case 2: Quote-only Custom URL checkout (no Store items)
        $this->postJson(route('order.cart.add'), [
            'platform_id'             => $this->ebay->id,
            'product_url'             => 'https://ebay.com/itm/OVERSIZE99',
            'product_name'            => 'Oversized Kayak',
            'estimated_product_price' => 350.00,
            'size_tier'               => 'oversized',
            'shipping_method'         => 'Standard Air',
            'quantity'                => 1,
        ])->assertOk();

        $quoteOnlyRes = $this->postJson(route('store.cart.checkout.quote'), [
            'customer_name'    => 'Quinn Quote',
            'customer_email'   => 'quinn@example.com',
            'customer_phone'   => '+15553334444',
            'shipping_address' => [
                'line1'       => '77 Harbor Rd',
                'city'        => 'Miami',
                'state'       => 'FL',
                'postal_code' => '33101',
                'country'     => 'United States',
            ],
        ])->assertOk()->assertJson(['success' => true]);

        $quoteOrder = Order::with('items')->where('customer_email', 'quinn@example.com')->first();
        $this->assertNotNull($quoteOrder);
        $this->assertSame('under_review', $quoteOrder->status);
        $this->assertSame('oversized', $quoteOrder->size_tier);
        $this->assertTrue((bool) $quoteOrder->items->first()->requires_manual_quote);
        $this->assertEmpty(session('order_cart'));

        $this->get($quoteOnlyRes->json('redirect'))
            ->assertOk()
            ->assertSee('Quote Request Submitted!');
    }
}
