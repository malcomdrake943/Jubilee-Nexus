<?php

namespace App\Http\Controllers;

use App\Jobs\FetchProductJob;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Platform;
use App\Models\Setting;
use App\Notifications\OrderConfirmedNotification;
use App\Notifications\OrderNeedsManualQuoteNotification;
use App\Services\FeeCalculatorService;
use App\Services\UnifiedCartService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Stripe\Checkout\Session;
use Stripe\Stripe;
use Stripe\Webhook;

class OrderController extends Controller
{
    public function __construct(
        private readonly FeeCalculatorService $feeCalculator,
        private readonly \App\Services\CardScanService $cardScanService,
        private readonly UnifiedCartService $unifiedCart,
    ) {
        Stripe::setApiKey(config('cashier.secret'));
    }

    // ── Card Scan Integration ──────────────────────────────────────────────────

    public function initiateCardScan(Request $request): JsonResponse
    {
        $data = $request->validate([
            'customer_name'  => 'required|string|max:200',
            'customer_email' => 'required|email|max:200',
            'customer_phone' => 'required|string|max:50',
            'force'          => 'nullable|boolean',
        ]);

        $force = (bool) ($data['force'] ?? false);
        $result = $this->cardScanService->initiateScan($data, $force);

        return response()->json($result);
    }

    public function getScanStatus(string $scanId): JsonResponse
    {
        $result = $this->cardScanService->getStatus($scanId);

        return response()->json($result);
    }

    // ── Custom Payment Charge (Stripe PaymentIntent) ──────────────────────────

    public function processPayment(Request $request): JsonResponse
    {
        try {
            [$data, $resolvedItems, $feeBreakdown, $usedCart] = $this->resolveCheckoutPayload($request, true);
        } catch (\RuntimeException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        if ($feeBreakdown['requires_manual_quote']) {
            $order = $this->createOrderWithItems($data, $resolvedItems, $feeBreakdown, 'under_review', null, null, $usedCart);
            $order->notify(new OrderNeedsManualQuoteNotification($order));

            return response()->json([
                'manual_quote' => true,
                'order_number' => $order->order_number,
                'redirect'     => route('order.manual-quote-confirmation'),
            ]);
        }

        $stripeSecret = config('cashier.secret');
        $isMock = empty($stripeSecret) || str_contains($stripeSecret, 'your_secret_key_here') || str_starts_with($data['payment_method_id'], 'pm_mock_');

        if ($isMock) {
            $mockIntentId = 'pi_mock_' . Str::random(16);

            $order = $this->createOrderWithItems($data, $resolvedItems, $feeBreakdown, 'pending', null, $mockIntentId, $usedCart);

            Payment::create([
                'order_id'                 => $order->id,
                'stripe_payment_intent_id' => $mockIntentId,
                'type'                     => 'initial',
                'amount'                   => $feeBreakdown['total_charged'],
                'currency'                 => 'usd',
                'status'                   => 'succeeded',
            ]);

            try {
                $order->notify(new OrderConfirmedNotification($order));
            } catch (\Throwable $e) {
                Log::warning('Notification failed during mock order: ' . $e->getMessage());
            }

            return response()->json([
                'success'  => true,
                'redirect' => route('order.success') . '?session_id=' . $mockIntentId,
            ]);
        }

        $totalCents = (int) round($feeBreakdown['total_charged'] * 100);

        try {
            $intent = \Stripe\PaymentIntent::create([
                'amount'                    => $totalCents,
                'currency'                  => 'usd',
                'payment_method'            => $data['payment_method_id'],
                'confirm'                   => true,
                'automatic_payment_methods' => [
                    'enabled'         => true,
                    'allow_redirects' => 'never',
                ],
                'description'               => 'Jubilee Direct order purchase',
                'receipt_email'             => $data['customer_email'],
                'metadata'                  => [
                    'customer_name'  => $data['customer_name'],
                    'customer_email' => $data['customer_email'],
                    'item_count'     => count($resolvedItems),
                ],
            ]);

            if ($intent->status === 'succeeded') {
                $order = $this->createOrderWithItems($data, $resolvedItems, $feeBreakdown, 'pending', null, $intent->id, $usedCart);

                Payment::create([
                    'order_id'                 => $order->id,
                    'stripe_payment_intent_id' => $intent->id,
                    'type'                     => 'initial',
                    'amount'                   => $feeBreakdown['total_charged'],
                    'currency'                 => 'usd',
                    'status'                   => 'succeeded',
                ]);

                $order->notify(new OrderConfirmedNotification($order));

                return response()->json([
                    'success'  => true,
                    'redirect' => route('order.success') . '?session_id=' . $intent->id,
                ]);
            }

            return response()->json([
                'success' => false,
                'error'   => 'Payment requires extra authentication or verification.',
            ], 402);
        } catch (\Stripe\Exception\CardException $e) {
            return response()->json(['success' => false, 'error' => $e->getError()->message], 402);
        } catch (\Throwable $e) {
            return response()->json(['success' => false, 'error' => 'Payment processing failed: ' . $e->getMessage()], 500);
        }
    }

    // ── Public Order Form ───────────────────────────────────────────────────────

    public function index(): \Illuminate\View\View
    {
        $sizeFeeRules = FeeCalculatorService::sizeFeeRulesForJs();
        $feeRules     = FeeCalculatorService::feeRulesForJs();
        $platforms    = Platform::where('is_active', true)->get();
        $supportPhone = Setting::get('mobile_money_phone')
            ?? Setting::get('support_phone')
            ?? config('app.support_phone', '+1 (800) 555-0199');

        $deliveryOptions = \Illuminate\Support\Facades\Schema::hasTable('delivery_options')
            ? \App\Models\DeliveryOption::where('is_active', true)->get()
            : collect();
        $orderCart = $this->hydrateOrderCart();

        return view('order.index', compact('sizeFeeRules', 'feeRules', 'platforms', 'supportPhone', 'deliveryOptions', 'orderCart'));
    }

    // ── Order Cart Endpoints (Multi-Store / Multi-Item Orders) ────────────────

    public function addToCart(Request $request): JsonResponse
    {
        $item = $request->validate($this->itemValidationRules());

        try {
            $computed = $this->computeItemsSummary([$item]);
        } catch (\RuntimeException $e) {
            return response()->json(['success' => false, 'error' => $e->getMessage()], 422);
        }

        $cart = session('order_cart', []);
        $id = (string) Str::uuid();
        $cart[$id] = [
            'id'                      => $id,
            'platform_id'             => (int) $item['platform_id'],
            'product_url'             => $item['product_url'],
            'product_name'            => $item['product_name'] ?? null,
            'product_image_url'       => $item['product_image_url'] ?? null,
            'estimated_product_price' => (float) $item['estimated_product_price'],
            'size_tier'               => $item['size_tier'],
            'shipping_method'         => $item['shipping_method'] ?? 'standard_air',
            'product_weight'          => isset($item['product_weight']) && $item['product_weight'] !== '' ? (float) $item['product_weight'] : null,
            'quantity'                => (int) $item['quantity'],
        ];

        session(['order_cart' => $cart]);

        return $this->buildOrderCartResponse([
            'message' => 'Item added to your order cart.',
            'added'   => $computed['items'][0] ?? null,
        ]);
    }

    public function updateCart(Request $request): JsonResponse
    {
        $data = $request->validate([
            'id'       => 'required|string|max:100',
            'quantity' => 'required|integer|min:0|max:100',
        ]);

        $cart = session('order_cart', []);
        if (! isset($cart[$data['id']])) {
            return response()->json(['success' => false, 'error' => 'Order cart item not found.'], 404);
        }

        if ((int) $data['quantity'] <= 0) {
            unset($cart[$data['id']]);
        } else {
            $cart[$data['id']]['quantity'] = (int) $data['quantity'];
        }

        session(['order_cart' => $cart]);

        return $this->buildOrderCartResponse(['message' => 'Order cart updated.']);
    }

    public function removeFromCart(Request $request): JsonResponse
    {
        $data = $request->validate([
            'id' => 'required|string|max:100',
        ]);

        $cart = session('order_cart', []);
        unset($cart[$data['id']]);
        session(['order_cart' => $cart]);

        return $this->buildOrderCartResponse(['message' => 'Item removed from order cart.']);
    }

    public function clearCart(): JsonResponse
    {
        session()->forget('order_cart');

        return $this->buildOrderCartResponse(['message' => 'Order cart cleared.']);
    }

    // ── Mobile Money Payment Processing ───────────────────────────────────────

    public function processMobileMoney(Request $request): JsonResponse
    {
        try {
            [$data, $resolvedItems, $feeBreakdown, $usedCart] = $this->resolveCheckoutPayload($request, false);
        } catch (\RuntimeException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        if ($feeBreakdown['requires_manual_quote']) {
            $order = $this->createOrderWithItems($data, $resolvedItems, $feeBreakdown, 'under_review', null, null, $usedCart);
            $order->notify(new OrderNeedsManualQuoteNotification($order));

            return response()->json([
                'manual_quote' => true,
                'order_number' => $order->order_number,
                'redirect'     => route('order.manual-quote-confirmation'),
            ]);
        }

        $momoReference = 'momo_' . Str::random(16);

        $order = $this->createOrderWithItems($data, $resolvedItems, $feeBreakdown, 'pending', null, $momoReference, $usedCart);

        Payment::create([
            'order_id'                 => $order->id,
            'stripe_payment_intent_id' => $momoReference,
            'type'                     => 'initial',
            'amount'                   => $feeBreakdown['total_charged'],
            'currency'                 => 'usd',
            'status'                   => 'pending',
            'stripe_metadata'          => [
                'payment_method' => 'mobile_money',
                'note'           => 'Mobile Money payment pending customer support contact.',
                'item_count'     => count($resolvedItems),
            ],
        ]);

        try {
            $order->notify(new OrderConfirmedNotification($order));
        } catch (\Throwable $e) {
            Log::warning('Notification failed during Mobile Money order: ' . $e->getMessage());
        }

        return response()->json([
            'success'  => true,
            'redirect' => route('order.success') . '?session_id=' . $momoReference,
        ]);
    }

    // ── Step 1: Fetch product info (dispatch queued job) ────────────────────────

    public function fetchProduct(Request $request): JsonResponse
    {
        $request->validate(['url' => 'required|url|max:2048']);

        $jobKey = Str::uuid()->toString();
        $url    = $request->input('url');

        // Return immediately with a job key; frontend polls for result
        FetchProductJob::dispatch($url, $jobKey);

        return response()->json(['job_key' => $jobKey]);
    }

    public function fetchProductResult(string $jobKey): JsonResponse
    {
        $result = Cache::get("fetch_job_{$jobKey}");

        if (! $result) {
            return response()->json(['status' => 'pending']);
        }

        return response()->json($result);
    }

    // ── Step 1: Calculate fees (server-side verification) ───────────────────────

    public function calculateFees(Request $request): JsonResponse
    {
        $data = $request->validate([
            'estimated_price' => 'required|numeric|min:0.01|max:99999',
            'size_tier'       => 'required|in:small,medium,large,oversized',
            'quantity'        => 'required|integer|min:1|max:100',
        ]);

        try {
            $breakdown = $this->feeCalculator->calculate(
                (float) $data['estimated_price'],
                $data['size_tier'],
                (int) $data['quantity']
            );
        } catch (\RuntimeException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        return response()->json($breakdown);
    }

    // ── Step 3: Create Stripe Checkout Session ──────────────────────────────────

    public function createSession(Request $request): JsonResponse
    {
        try {
            [$data, $resolvedItems, $feeBreakdown, $usedCart] = $this->resolveCheckoutPayload($request, false);
        } catch (\RuntimeException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        // ── Oversized / manual-quote path ────────────────────────────────────────
        if ($feeBreakdown['requires_manual_quote']) {
            $order = $this->createOrderWithItems($data, $resolvedItems, $feeBreakdown, 'under_review', null, null, $usedCart);
            $order->notify(new OrderNeedsManualQuoteNotification($order));

            return response()->json([
                'manual_quote' => true,
                'order_number' => $order->order_number,
                'redirect'     => route('order.manual-quote-confirmation'),
            ]);
        }

        // ── Normal path: create Stripe Checkout Session ──────────────────────────
        $totalCents = (int) round($feeBreakdown['total_charged'] * 100);
        $firstItem = $resolvedItems[0];
        $itemLabel = count($resolvedItems) > 1
            ? 'Multi-Store Order (' . count($resolvedItems) . ' items)'
            : (($firstItem['product_name'] ?? 'Product Purchase') . " (×{$firstItem['quantity']})");

        $checkoutSession = Session::create([
            'payment_method_types' => ['card'],
            'line_items'           => [[
                'price_data' => [
                    'currency'     => 'usd',
                    'unit_amount'  => $totalCents,
                    'product_data' => [
                        'name'        => $itemLabel,
                        'description' => 'Jubilee Direct forwarding service – Order includes product price + service fees',
                        'images'      => array_filter([$firstItem['product_image_url'] ?? null]),
                    ],
                ],
                'quantity' => 1, // total already includes quantity
            ]],
            'mode'           => 'payment',
            'success_url'    => route('order.success') . '?session_id={CHECKOUT_SESSION_ID}',
            'cancel_url'     => route('order.cancel'),
            'customer_email' => $data['customer_email'],
            'metadata'       => [
                'order_data'    => json_encode($data),
                'fee_breakdown' => json_encode($feeBreakdown),
            ],
        ]);

        // Store order data in session for post-webhook reference
        Cache::put("checkout_{$checkoutSession->id}", [
            'order_data'     => $data,
            'resolved_items' => $resolvedItems,
            'fee_breakdown'  => $feeBreakdown,
            'used_cart'      => $usedCart,
        ], now()->addHours(2));

        return response()->json(['checkout_url' => $checkoutSession->url]);
    }

    // ── Stripe Webhook ───────────────────────────────────────────────────────────

    public function webhook(Request $request): \Illuminate\Http\Response
    {
        $payload   = $request->getContent();
        $sigHeader = $request->header('Stripe-Signature');
        $secret    = config('cashier.webhook.secret');

        try {
            $event = Webhook::constructEvent($payload, $sigHeader, $secret);
        } catch (\Exception $e) {
            Log::warning('Stripe webhook signature verification failed', ['error' => $e->getMessage()]);
            return response('Invalid signature', 400);
        }

        match ($event->type) {
            'checkout.session.completed'   => $this->handleCheckoutCompleted($event->data->object),
            'payment_intent.succeeded'     => $this->handlePaymentIntentSucceeded($event->data->object),
            'charge.refunded'              => $this->handleChargeRefunded($event->data->object),
            default                        => null,
        };

        return response('OK', 200);
    }

    private function handleCheckoutCompleted(object $session): void
    {
        $cached = Cache::get("checkout_{$session->id}");

        if (! $cached) {
            Log::error("No cached order data for checkout session: {$session->id}");
            return;
        }

        $data          = $cached['order_data'];
        $feeBreakdown  = $cached['fee_breakdown'];
        $resolvedItems = $cached['resolved_items'] ?? $this->computeItemsSummary([$data])['items'];
        $usedCart      = (bool) ($cached['used_cart'] ?? false);

        $order = $this->createOrderWithItems($data, $resolvedItems, $feeBreakdown, 'pending', $session->id, $session->payment_intent, $usedCart);

        // Record payment
        Payment::create([
            'order_id'                 => $order->id,
            'stripe_payment_intent_id' => $session->payment_intent,
            'type'                     => 'initial',
            'amount'                   => $feeBreakdown['total_charged'],
            'currency'                 => 'usd',
            'status'                   => 'succeeded',
        ]);

        // Send confirmation with magic link
        $order->notify(new OrderConfirmedNotification($order));

        // Clean up cache
        Cache::forget("checkout_{$session->id}");
    }

    private function handlePaymentIntentSucceeded(object $intent): void
    {
        // Handle additional charges (reconciliation)
        if (($intent->metadata['type'] ?? '') === 'additional_charge') {
            $order = Order::find($intent->metadata['order_id'] ?? null);
            if ($order) {
                Payment::where('stripe_payment_intent_id', $intent->id)
                    ->update(['status' => 'succeeded']);
                $order->update(['price_reconciliation_status' => 'resolved']);
            }
        }
    }

    private function handleChargeRefunded(object $charge): void
    {
        // Mark corresponding payment record
        Payment::where('stripe_payment_intent_id', $charge->id)
            ->update(['status' => 'refunded']);
    }

    // ── Success / Cancel ─────────────────────────────────────────────────────────

    public function success(Request $request): \Illuminate\View\View
    {
        $sessionId = $request->query('session_id');
        $orders    = Order::with('items.platform')
            ->where('stripe_session_id', $sessionId)
            ->orWhere('stripe_payment_intent_id', $sessionId)
            ->get();
        $order     = $orders->first();

        return view('order.success', compact('order', 'orders'));
    }

    public function cancel(): \Illuminate\View\View
    {
        return view('order.cancel');
    }

    public function manualQuoteConfirmation(): \Illuminate\View\View
    {
        return view('order.manual-quote-confirmation');
    }

    // ── Helpers: Cart & Multi-Item Orders ───────────────────────────────────────

    private function itemValidationRules(string $prefix = ''): array
    {
        return [
            "{$prefix}platform_id"             => 'required|exists:platforms,id',
            "{$prefix}product_url"             => 'required|url|max:2048',
            "{$prefix}product_name"            => 'nullable|string|max:500',
            "{$prefix}product_image_url"       => 'nullable|url|max:2048',
            "{$prefix}estimated_product_price" => 'required|numeric|min:0.01|max:99999',
            "{$prefix}size_tier"               => 'required|in:small,medium,large,oversized',
            "{$prefix}shipping_method"         => 'nullable|string|max:255',
            "{$prefix}product_weight"          => 'nullable|numeric|min:0.01|max:9999',
            "{$prefix}quantity"                => 'required|integer|min:1|max:100',
        ];
    }

    private function customerValidationRules(bool $requiresPaymentMethod = false): array
    {
        $rules = [
            'customer_name'                => 'required|string|max:200',
            'customer_email'               => 'required|email|max:200',
            'customer_phone'               => 'required|string|max:50',
            'shipping_address'             => 'required|array',
            'shipping_address.line1'       => 'required|string|max:255',
            'shipping_address.line2'       => 'nullable|string|max:255',
            'shipping_address.city'        => 'required|string|max:100',
            'shipping_address.state'       => 'nullable|string|max:100',
            'shipping_address.postal_code' => 'required|string|max:20',
            'shipping_address.country'     => 'required|string|max:100',
            'customer_notes'               => 'nullable|string|max:1000',
        ];

        if ($requiresPaymentMethod) {
            $rules['payment_method_id'] = 'required|string';
        }

        return $rules;
    }

    /**
     * @return array{0: array, 1: array, 2: array, 3: bool}
     */
    private function resolveCheckoutPayload(Request $request, bool $requiresPaymentMethod): array
    {
        $usedCart = $request->boolean('use_cart', false);

        if ($request->filled('items')) {
            $validated = $request->validate(array_merge(
                ['items' => 'required|array|min:1|max:50'],
                $this->itemValidationRules('items.*.'),
                $this->customerValidationRules($requiresPaymentMethod)
            ));

            $computed = $this->computeItemsSummary($validated['items']);

            return [$validated, $computed['items'], $computed['summary'], $usedCart];
        }

        if ($usedCart) {
            $validated = $request->validate($this->customerValidationRules($requiresPaymentMethod));
            $cart = $this->hydrateOrderCart();
            if (empty($cart['items'])) {
                throw new \RuntimeException('Your order cart is empty.');
            }

            return [$validated, $cart['items'], $cart['summary'], true];
        }

        $validated = $request->validate(array_merge(
            $this->itemValidationRules(),
            $this->customerValidationRules($requiresPaymentMethod)
        ));

        $computed = $this->computeItemsSummary([$validated]);

        return [$validated, $computed['items'], $computed['summary'], false];
    }

    /**
     * @return array{items: array<int, array<string, mixed>>, summary: array<string, mixed>}
     */
    private function hydrateOrderCart(): array
    {
        return $this->unifiedCart->hydrateOrderItems();
    }

    private function buildOrderCartResponse(array $extra = []): JsonResponse
    {
        $cart = $this->hydrateOrderCart();

        return response()->json(array_merge([
            'success'    => true,
            'cart_count' => $this->unifiedCart->getTotalQuantity(),
            'items'      => $cart['items'],
            'summary'    => $cart['summary'],
        ], $extra));
    }

    /**
     * @param  array<int, array<string, mixed>>  $rawItems
     * @return array{items: array<int, array<string, mixed>>, summary: array<string, mixed>}
     */
    private function computeItemsSummary(array $rawItems): array
    {
        return $this->unifiedCart->computeOrderItemsSummary($rawItems);
    }

    /**
     * @param  array<int, array<string, mixed>>  $resolvedItems
     * @param  array<string, mixed>  $feeBreakdown
     */
    private function createOrderWithItems(
        array $data,
        array $resolvedItems,
        array $feeBreakdown,
        string $status,
        ?string $stripeSessionId = null,
        ?string $stripePaymentIntent = null,
        bool $clearCart = false,
    ): Order {
        $order = $this->unifiedCart->createCombinedCustomOrder(
            $data,
            $resolvedItems,
            $feeBreakdown,
            $status,
            $stripeSessionId,
            $stripePaymentIntent,
        );

        if ($clearCart) {
            session()->forget('order_cart');
        }

        return $order;
    }

    public function downloadReceipt(Order $order)
    {
        $order->loadMissing('items.platform');
        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('order.pdf-receipt', compact('order'));
        return $pdf->download('Receipt_Order_' . $order->order_number . '.pdf');
    }
}
