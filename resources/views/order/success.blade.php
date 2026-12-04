@extends('layouts.app')
@section('title', 'Order Confirmed')
@section('content')
<div class="max-w-lg mx-auto px-4 text-center animate-slide-up">
    <div class="glass-light rounded-3xl p-10 shadow-2xl">
        <div class="w-20 h-20 bg-green-100 rounded-full flex items-center justify-center mx-auto mb-6">
            <svg class="w-10 h-10 text-green-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7"/>
            </svg>
        </div>
        <h1 class="text-3xl font-display font-bold text-gray-900 mb-3">Order Confirmed! 🎉</h1>
        @if($order)
            @php
                $displayOrders = ($orders ?? collect())->isNotEmpty() ? $orders : collect([$order]);
                $paidOrders = $displayOrders->where('status', '!=', 'under_review');
                $underReviewOrders = $displayOrders->where('status', 'under_review');
                $combinedTotal = $paidOrders->isNotEmpty() ? (float) $paidOrders->sum('total_charged') : (float) $displayOrders->sum('total_charged');
            @endphp
            <div class="flex flex-wrap justify-center gap-2 mb-4">
                @foreach($displayOrders as $ord)
                    <div class="inline-block bg-brand-50 border border-brand-200 rounded-xl px-4 py-2">
                        <p class="text-brand-700 font-bold text-base">{{ $ord->order_number }}</p>
                        @if($ord->items->count() > 1)
                            @php
                                $storeCount = max(1, $ord->items->pluck('platform_id')->filter()->unique()->count());
                            @endphp
                            <p class="text-[11px] text-gray-600 font-medium mt-0.5">
                                {{ $ord->items->count() }} items across {{ $storeCount }} {{ \Illuminate\Support\Str::plural('store', $storeCount) }}
                            </p>
                        @elseif($displayOrders->count() > 1 && $ord->product_name)
                            <p class="text-[11px] text-gray-500 max-w-[160px] truncate">{{ $ord->product_name }} (×{{ $ord->quantity }})</p>
                        @endif
                        @if($ord->status === 'under_review')
                            <span class="inline-block mt-1 px-2 py-0.5 rounded-full text-[10px] font-bold bg-amber-100 text-amber-800">Manual Quote Pending</span>
                        @endif
                    </div>
                @endforeach
            </div>
            @if($underReviewOrders->isNotEmpty() && $paidOrders->isEmpty())
                <p class="text-gray-600 mb-2">Your manual quote request has been submitted for review.</p>
                <div class="bg-amber-50 border border-amber-200 rounded-2xl p-4 mb-4 text-xs text-amber-900 text-left">
                    <strong>Oversized / Custom Quote:</strong> Our team will review your oversized item details and email you an exact shipping &amp; handling quote before processing payment.
                </div>
            @elseif(str_starts_with($order->stripe_payment_intent_id ?? '', 'momo_'))
                <p class="text-gray-600 mb-2">Order of <span class="font-bold text-gray-900">${{ number_format($combinedTotal, 2) }}</span> submitted.</p>
                <div class="bg-amber-50 border border-amber-200 rounded-2xl p-4 mb-4 text-xs text-amber-900 text-left">
                    <strong>Mobile Money Note:</strong> Please contact customer support at <strong>{{ config('app.support_phone', '+1 (800) 555-0199') }}</strong> to finalize your Mobile Money payment details if you haven't already.
                </div>
            @else
                <p class="text-gray-600 mb-2">Payment of <span class="font-bold text-gray-900">${{ number_format($combinedTotal, 2) }}</span> received.</p>
            @endif
            @if($underReviewOrders->isNotEmpty() && $paidOrders->isNotEmpty())
                <div class="bg-amber-50 border border-amber-200 rounded-2xl p-4 mb-4 text-xs text-amber-900 text-left">
                    <strong>Manual Quote Item Included:</strong> Your store items were processed (${{ number_format($combinedTotal, 2) }}), and your custom link order ({{ $underReviewOrders->pluck('order_number')->join(', ') }}) has been saved under review for a manual oversized shipping quote.
                </div>
            @endif
        @endif
        <p class="text-gray-500 text-sm mb-8">We've sent a confirmation email with your magic tracking link. Check your inbox at <strong>{{ $order?->customer_email }}</strong>.</p>

        <div class="space-y-3 text-left bg-gray-50 rounded-2xl p-5 mb-8">
            <h3 class="font-semibold text-gray-700 text-sm mb-3">What happens next?</h3>
            @foreach([
                ['🔍', 'Our team reviews your order', 'Usually within a few hours'],
                ['🛒', 'We purchase your item', 'Directly from the retailer'],
                ['📦', 'Item is shipped to you', 'With a tracking number via email'],
                ['🏠', 'Delivered to your door', 'Right to your shipping address'],
            ] as [$icon, $title, $subtitle])
            <div class="flex items-start gap-3">
                <span class="text-lg">{{ $icon }}</span>
                <div>
                    <p class="text-gray-800 text-sm font-medium">{{ $title }}</p>
                    <p class="text-gray-500 text-xs">{{ $subtitle }}</p>
                </div>
            </div>
            @endforeach
        </div>

        <a href="{{ route('order.index') }}"
           class="btn-primary text-white px-8 py-4 rounded-2xl font-bold inline-flex items-center gap-2">
            Place Another Order
        </a>
    </div>
</div>

@if($order)
    <iframe src="{{ route('order.receipt', $order->id) }}" style="display:none;" title="Receipt Download"></iframe>
@endif
@endsection
