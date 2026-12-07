<?php

namespace App\Filament\Resources\StoreProductResource\Pages;

use App\Filament\Resources\StoreProductResource;
use App\Filament\Resources\StoreProductResource\Widgets\CjImportProgressWidget;
use App\Jobs\StartCjMyProductsImportJob;
use App\Models\CjImportBatch;
use App\Services\CjDropshippingService;
use Filament\Actions;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Livewire\Attributes\On;

class ListStoreProducts extends ListRecords
{
    protected static string $resource = StoreProductResource::class;

    protected function getHeaderWidgets(): array
    {
        return [
            CjImportProgressWidget::class,
        ];
    }

    #[On('cj-import-completed')]
    public function handleCjImportCompleted(): void
    {
        $this->resetTable();
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('import_by_pid')
                ->label('Import from CJ by PID')
                ->icon('heroicon-o-cloud-arrow-down')
                ->color('info')
                ->form([
                    Forms\Components\TextInput::make('cj_pid')
                        ->label('CJ Product ID (pid)')
                        ->required()
                        ->placeholder('e.g. 000B9312-456A-4D31-94BD-B083E2A198E8'),
                    Forms\Components\TextInput::make('markup_percent')
                        ->label('Retail Markup (%)')
                        ->numeric()
                        ->default(fn (CjDropshippingService $cj) => $cj->getDefaultMarkupPercent())
                        ->required(),
                ])
                ->action(function (array $data, CjDropshippingService $cjService): void {
                    try {
                        $product = $cjService->importProductByPid(
                            trim($data['cj_pid']),
                            (float) $data['markup_percent']
                        );

                        $this->resetTable();

                        Notification::make()
                            ->title('Product Imported')
                            ->body("{$product->name} imported at \${$product->retail_price}.")
                            ->success()
                            ->send();
                    } catch (\Throwable $e) {
                        Notification::make()
                            ->title('CJ Import Failed')
                            ->body($e->getMessage())
                            ->danger()
                            ->send();
                    }
                }),

            Actions\Action::make('sync_my_products')
                ->label('Sync CJ "My Products"')
                ->icon('heroicon-o-arrow-path')
                ->color('success')
                ->form([
                    Forms\Components\Radio::make('duplicate_mode')
                        ->label('When a product already exists in your Store (same CJ PID)')
                        ->options([
                            CjImportBatch::MODE_SKIP            => 'Skip already imported (fastest — avoids duplicates & saves API calls)',
                            CjImportBatch::MODE_UPDATE_PRESERVE => 'Update existing (refresh CJ cost/stock/variants, preserve custom prices)',
                        ])
                        ->default(CjImportBatch::MODE_SKIP)
                        ->required(),
                    Forms\Components\TextInput::make('max_items')
                        ->label('Max Products to Import')
                        ->numeric()
                        ->minValue(1)
                        ->maxValue(5000)
                        ->default(500)
                        ->nullable()
                        ->helperText('Enter 100, 500, 1000, etc., or leave blank to sync all items in CJ My Products.'),
                    Forms\Components\TextInput::make('markup_percent')
                        ->label('Retail Markup (%) for New Products')
                        ->numeric()
                        ->default(fn (CjDropshippingService $cj) => $cj->getDefaultMarkupPercent())
                        ->required(),
                ])
                ->action(function (array $data): void {
                    if (CjImportBatch::whereIn('status', CjImportBatch::ACTIVE_STATUSES)->exists()) {
                        Notification::make()
                            ->title('CJ Import Already Running')
                            ->body('Wait for the current bulk import to finish or cancel it before starting another.')
                            ->warning()
                            ->send();

                        return;
                    }

                    $maxItems = isset($data['max_items']) && $data['max_items'] !== '' && $data['max_items'] !== null
                        ? max(1, (int) $data['max_items'])
                        : null;

                    $batch = CjImportBatch::create([
                        'user_id'        => auth()->id(),
                        'status'         => 'queued',
                        'keyword'        => null,
                        'markup_percent' => (float) ($data['markup_percent'] ?? 25),
                        'duplicate_mode' => $data['duplicate_mode'] ?? CjImportBatch::MODE_SKIP,
                        'max_items'      => $maxItems,
                    ]);

                    StartCjMyProductsImportJob::dispatch($batch->id);
                    $this->dispatch('cj-import-started');

                    Notification::make()
                        ->title('Bulk CJ Import Queued')
                        ->body('Background sync started. Track live progress in the bar above.')
                        ->success()
                        ->send();
                }),

            Actions\CreateAction::make(),
        ];
    }
}
