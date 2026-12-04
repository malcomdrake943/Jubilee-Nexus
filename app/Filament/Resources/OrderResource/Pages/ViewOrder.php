<?php

namespace App\Filament\Resources\OrderResource\Pages;

use App\Filament\Resources\OrderResource;
use Filament\Actions;
use Filament\Resources\Pages\ViewRecord;
use Filament\Infolists\Infolist;
use Filament\Infolists\Components;

class ViewOrder extends ViewRecord
{
    protected static string $resource = OrderResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\EditAction::make(),
        ];
    }

    public function infolist(Infolist $infolist): Infolist
    {
        return $infolist->schema([
            Components\Section::make('Order Summary')->schema([
                Components\TextEntry::make('order_number')->weight('bold'),
                Components\TextEntry::make('status')->badge(),
                Components\TextEntry::make('created_at')->dateTime(),
                Components\TextEntry::make('customer_name'),
                Components\TextEntry::make('customer_email'),
                Components\TextEntry::make('customer_phone'),
            ])->columns(3),

            Components\Section::make('Ordered Items')
                ->schema([
                    Components\RepeatableEntry::make('items')
                        ->label('')
                        ->schema([
                            Components\TextEntry::make('platform.name')
                                ->label('Store / Platform')
                                ->default(fn ($record) => ucfirst($record->source_platform ?? 'other'))
                                ->badge(),
                            Components\TextEntry::make('product_name')
                                ->label('Product')
                                ->default('Custom Product')
                                ->weight('bold'),
                            Components\TextEntry::make('product_url')
                                ->label('Product Link')
                                ->url(fn ($state) => $state)
                                ->openUrlInNewTab()
                                ->limit(45)
                                ->columnSpan(2),
                            Components\TextEntry::make('quantity')
                                ->label('Qty'),
                            Components\TextEntry::make('estimated_product_price')
                                ->label('Unit Price')
                                ->formatStateUsing(fn ($state) => $state !== null ? '$' . number_format((float) $state, 2) : '-'),
                            Components\TextEntry::make('size_tier')
                                ->label('Size')
                                ->badge(),
                            Components\TextEntry::make('shipping_method')
                                ->label('Shipping'),
                            Components\TextEntry::make('product_weight')
                                ->label('Weight')
                                ->formatStateUsing(fn ($state) => $state ? "{$state} kg" : '-'),
                            Components\TextEntry::make('service_fee')
                                ->label('Service Fee')
                                ->formatStateUsing(fn ($state) => $state !== null ? '$' . number_format((float) $state, 2) : '-'),
                            Components\TextEntry::make('size_handling_fee')
                                ->label('Handling Fee')
                                ->formatStateUsing(fn ($state) => $state !== null ? '$' . number_format((float) $state, 2) : '-'),
                            Components\TextEntry::make('item_total')
                                ->label('Item Total')
                                ->formatStateUsing(fn ($state, $record) => $record->requires_manual_quote ? 'Manual Quote' : ($state !== null ? '$' . number_format((float) $state, 2) : '-'))
                                ->weight('bold'),
                        ])
                        ->columns(4)
                        ->columnSpanFull(),
                ])
                ->visible(fn ($record) => $record->items->isNotEmpty()),

            Components\Section::make('Product')
                ->visible(fn ($record) => ! $record->items()->exists())
                ->schema([
                    Components\TextEntry::make('product_url')->url(fn ($state) => $state)->openUrlInNewTab()->columnSpan(2),
                    Components\TextEntry::make('product_name'),
                    Components\TextEntry::make('source_platform')->badge(),
                    Components\TextEntry::make('size_tier'),
                    Components\TextEntry::make('quantity'),
                ])->columns(3),

            Components\Section::make('Pricing')->schema([
                Components\TextEntry::make('estimated_product_price')
                    ->formatStateUsing(fn ($state) => $state !== null ? '$' . number_format((float) $state, 2) : '-'),
                Components\TextEntry::make('final_product_price')
                    ->formatStateUsing(fn ($state) => $state !== null ? '$' . number_format((float) $state, 2) : '-'),
                Components\TextEntry::make('service_fee')
                    ->formatStateUsing(fn ($state) => $state !== null ? '$' . number_format((float) $state, 2) : '-'),
                Components\TextEntry::make('size_handling_fee')
                    ->formatStateUsing(fn ($state) => $state !== null ? '$' . number_format((float) $state, 2) : '-'),
                Components\TextEntry::make('total_charged')
                    ->formatStateUsing(fn ($state) => $state !== null ? '$' . number_format((float) $state, 2) : '-')
                    ->weight('bold'),
                Components\TextEntry::make('price_reconciliation_status')->badge(),
            ])->columns(3),

            Components\Section::make('Shipping Address')->schema([
                Components\TextEntry::make('shipping_address')
                    ->formatStateUsing(function ($state) {
                        $addr = is_array($state) ? $state : (array) $state;
                        return implode(', ', array_filter([
                            $addr['line1'] ?? '',
                            $addr['line2'] ?? '',
                            $addr['city'] ?? '',
                            $addr['state'] ?? '',
                            $addr['postal_code'] ?? '',
                            $addr['country'] ?? '',
                        ]));
                    })
                    ->columnSpan(3),
            ])->columns(3),

            Components\Section::make('Tracking')->schema([
                Components\TextEntry::make('tracking_carrier'),
                Components\TextEntry::make('tracking_number'),
            ])->columns(2),

            Components\Section::make('Notes')->schema([
                Components\TextEntry::make('customer_notes')->columnSpan(2),
            ]),
        ]);
    }
}
