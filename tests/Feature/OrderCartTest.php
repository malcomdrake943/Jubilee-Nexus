<?php

namespace Tests\Feature;

use App\Filament\Resources\OrderResource;
use App\Filament\Resources\OrderResource\Pages\ViewOrder;
use App\Models\DeliveryOption;
use App\Models\FeeRule;
use App\Models\Order;
use App\Models\Platform;
use App\Models\SizeFeeRule;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\TestCase;

class OrderCartTest extends TestCase
{
    use RefreshDatabase;

    private Platform $amazon;

    private Platform $ebay;

    private Platform $walmart;

    protected function setUp(): void
    {
        parent::setUp();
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
        $this->walmart = Platform::create(['name' => 'Walmart', 'url' => 'https://walmart.com', 'logo' => 'platforms/walmart.png', 'is_active' => true]);
    }

    public function test_order_cart_add_update_remove_and_multi_store_card_checkout_creates_single_combined_order(): void
    {
        // Add item 1 from Amazon: $100 x 1, small ($0) -> 10% fee ($10) -> item total $110
        $res1 = $this->postJson(route('order.cart.add'), [
            'platform_id'             => $this->amazon->id,
            'product_url'             => 'https://amazon.com/dp/B001TEST',
            'product_name'            => 'Sony Wireless Headphones',
            'estimated_product_price' => 100.00,
            'size_tier'               => 'small',
            'shipping_method'         => 'Standard Air',
            'quantity'                => 1,
        ])->assertOk()->assertJsonPath('summary.item_count', 1);

        $amazonItemId = $res1->json('items.0.id');

        // Add item 2 from eBay: $50 x 1, medium (+$5) -> 10% fee ($5) + $5 -> item total $60
        $res2 = $this->postJson(route('order.cart.add'), [
            'platform_id'             => $this->ebay->id,
            'product_url'             => 'https://ebay.com/itm/123456',
            'product_name'            => 'Vintage Mechanical Keyboard',
            'estimated_product_price' => 50.00,
            'size_tier'               => 'medium',
            'shipping_method'         => 'Standard Air',
            'quantity'                => 1,
        ])->assertOk()
            ->assertJsonPath('summary.item_count', 2)
            ->assertJsonPath('summary.store_count', 2);

        $ebayItemId = $res2->json('items.1.id');

        // Add item 3 from Walmart, then remove it
        $res3 = $this->postJson(route('order.cart.add'), [
            'platform_id'             => $this->walmart->id,
            'product_url'             => 'https://walmart.com/ip/999',
            'product_name'            => 'Desk Lamp',
            'estimated_product_price' => 25.00,
            'size_tier'               => 'small',
            'shipping_method'         => 'Standard Air',
            'quantity'                => 1,
        ])->assertOk()->assertJsonPath('summary.item_count', 3);

        $walmartItemId = $res3->json('items.2.id');

        $this->postJson(route('order.cart.remove'), ['id' => $walmartItemId])
            ->assertOk()
            ->assertJsonPath('summary.item_count', 2);

        // Update eBay quantity from 1 -> 2 ($50 x 2 = $100 subtotal, $10 tier fee, $5 handling = $115)
        // Combined with Amazon ($110) = $225 total charged ($200 subtotal + $20 tier_fee + $5 size_fee)
        $this->postJson(route('order.cart.update'), [
            'id'       => $ebayItemId,
            'quantity' => 2,
        ])->assertOk()
            ->assertJsonPath('summary.total_quantity', 3)
            ->assertJsonPath('summary.subtotal', 200)
            ->assertJsonPath('summary.tier_fee', 20)
            ->assertJsonPath('summary.size_fee', 5)
            ->assertJsonPath('summary.total_charged', 225);

        // Order page renders cart items and store names
        $this->get(route('order.index'))
            ->assertOk()
            ->assertSee('🛒 Order Cart')
            ->assertSee('Sony Wireless Headphones')
            ->assertSee('Vintage Mechanical Keyboard');

        // Checkout entire multi-store Order Cart in ONE order via Card
        $checkout = $this->postJson(route('order.charge'), [
            'use_cart'          => true,
            'payment_method_id' => 'pm_mock_order_cart',
            'customer_name'     => 'Diana Multi',
            'customer_email'    => 'diana@example.com',
            'customer_phone'    => '+15552223333',
            'shipping_address'  => [
                'line1'       => '100 First Ave',
                'city'        => 'Chicago',
                'state'       => 'IL',
                'postal_code' => '60601',
                'country'     => 'United States',
            ],
        ]);

        $checkout->assertOk()->assertJson(['success' => true]);

        $this->assertSame(1, Order::count());
        $order = Order::with('items.platform')->first();
        $this->assertSame(3, $order->quantity);
        $this->assertSame('medium', $order->size_tier);
        $this->assertEquals(20.00, (float) $order->service_fee);
        $this->assertEquals(5.00, (float) $order->size_handling_fee);
        $this->assertEquals(225.00, (float) $order->total_charged);
        $this->assertCount(2, $order->items);
        $this->assertSame('Amazon', $order->items[0]->platform->name);
        $this->assertSame('eBay', $order->items[1]->platform->name);
        $this->assertSame(1, $order->items[0]->quantity);
        $this->assertSame(2, $order->items[1]->quantity);
        $this->assertEmpty(session('order_cart'));

        // Confirmation, Tracking, PDF Receipt, and Admin ViewOrder render all items
        $this->get($checkout->json('redirect'))
            ->assertOk()
            ->assertSee($order->order_number)
            ->assertSee('2 items across 2 stores')
            ->assertSee('$225.00');

        $this->get(route('order.track-public', ['order_number' => $order->order_number]))
            ->assertOk()
            ->assertSee('Sony Wireless Headphones')
            ->assertSee('Vintage Mechanical Keyboard');

        $receiptRes = $this->get(route('order.receipt', $order));
        $receiptRes->assertOk();

        $admin = User::factory()->create(['role' => 'superadmin']);
        $this->actingAs($admin);

        Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])
            ->assertSuccessful()
            ->assertSee('Sony Wireless Headphones')
            ->assertSee('Vintage Mechanical Keyboard');

        Livewire::test(OrderResource\Pages\ListOrders::class)
            ->assertSuccessful()
            ->assertSee('2 items');
    }

    public function test_order_cart_mobile_money_and_oversized_manual_quote_combined_order(): void
    {
        // Mobile Money multi-store checkout
        $this->postJson(route('order.cart.add'), [
            'platform_id'             => $this->amazon->id,
            'product_url'             => 'https://amazon.com/dp/MM1',
            'product_name'            => 'Amazon Tablet',
            'estimated_product_price' => 80.00,
            'size_tier'               => 'small',
            'shipping_method'         => 'Standard Air',
            'quantity'                => 1,
        ])->assertOk();

        $this->postJson(route('order.cart.add'), [
            'platform_id'             => $this->walmart->id,
            'product_url'             => 'https://walmart.com/ip/MM2',
            'product_name'            => 'Walmart Blender',
            'estimated_product_price' => 40.00,
            'size_tier'               => 'small',
            'shipping_method'         => 'Standard Air',
            'quantity'                => 1,
        ])->assertOk();

        $mmRes = $this->postJson(route('order.mobile-money'), [
            'use_cart'         => true,
            'customer_name'    => 'Sam Momo',
            'customer_email'   => 'sam@example.com',
            'customer_phone'   => '+231555111222',
            'shipping_address' => [
                'line1'       => '20 Sinkor Rd',
                'city'        => 'Monrovia',
                'postal_code' => '1000',
                'country'     => 'Liberia',
            ],
        ])->assertOk()->assertJson(['success' => true]);

        $mmOrder = Order::where('customer_email', 'sam@example.com')->with('items')->first();
        $this->assertNotNull($mmOrder);
        $this->assertEquals(132.00, (float) $mmOrder->total_charged); // ($80 + $8) + ($40 + $4)
        $this->assertCount(2, $mmOrder->items);
        $this->assertEmpty(session('order_cart'));

        // Multi-store cart with 1 Oversized item marks combined order as under_review
        $this->postJson(route('order.cart.add'), [
            'platform_id'             => $this->amazon->id,
            'product_url'             => 'https://amazon.com/dp/OV1',
            'product_name'            => 'Small Phone Case',
            'estimated_product_price' => 20.00,
            'size_tier'               => 'small',
            'shipping_method'         => 'Standard Air',
            'quantity'                => 1,
        ])->assertOk();

        $this->postJson(route('order.cart.add'), [
            'platform_id'             => $this->ebay->id,
            'product_url'             => 'https://ebay.com/itm/OV2',
            'product_name'            => '65-inch Commercial TV',
            'estimated_product_price' => 600.00,
            'size_tier'               => 'oversized',
            'shipping_method'         => 'Sea Freight',
            'quantity'                => 1,
        ])->assertOk()->assertJsonPath('summary.requires_manual_quote', true);

        $this->postJson(route('order.charge'), [
            'use_cart'          => true,
            'payment_method_id' => 'pm_mock_ignored',
            'customer_name'     => 'Omar Quote',
            'customer_email'    => 'omar@example.com',
            'customer_phone'    => '+15554445555',
            'shipping_address'  => [
                'line1'       => '55 Broadway',
                'city'        => 'New York',
                'postal_code' => '10006',
                'country'     => 'United States',
            ],
        ])->assertOk()->assertJson(['manual_quote' => true]);

        $quoteOrder = Order::where('customer_email', 'omar@example.com')->with('items')->first();
        $this->assertSame('under_review', $quoteOrder->status);
        $this->assertSame('oversized', $quoteOrder->size_tier);
        $this->assertCount(2, $quoteOrder->items);
    }

    public function test_legacy_single_item_order_checkout_remains_compatible(): void
    {
        $res = $this->postJson(route('order.charge'), [
            'platform_id'             => $this->amazon->id,
            'payment_method_id'       => 'pm_mock_legacy',
            'product_url'             => 'https://amazon.com/dp/LEGACY1',
            'product_name'            => 'Legacy Single Watch',
            'estimated_product_price' => 100.00,
            'size_tier'               => 'small',
            'shipping_method'         => 'Standard Air',
            'quantity'                => 1,
            'customer_name'           => 'Liam Single',
            'customer_email'          => 'liam@example.com',
            'customer_phone'          => '+15557778888',
            'shipping_address'        => [
                'line1'       => '1 Legacy Way',
                'city'        => 'Austin',
                'postal_code' => '78701',
                'country'     => 'United States',
            ],
        ])->assertOk()->assertJson(['success' => true]);

        $order = Order::where('customer_email', 'liam@example.com')->with('items')->first();
        $this->assertNotNull($order);
        $this->assertEquals(110.00, (float) $order->total_charged);
        $this->assertCount(1, $order->items);
        $this->get($res->json('redirect'))->assertOk()->assertSee($order->order_number);
    }
}
