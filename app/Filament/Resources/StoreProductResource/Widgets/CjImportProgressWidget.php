<?php

namespace App\Filament\Resources\StoreProductResource\Widgets;

use App\Filament\Resources\StoreProductResource\Pages\ListStoreProducts;
use App\Models\CjImportBatch;
use Filament\Notifications\Notification;
use Filament\Widgets\Widget;
use Livewire\Attributes\On;

class CjImportProgressWidget extends Widget
{
    protected static string $view = 'filament.widgets.cj-import-progress-widget';

    protected int|string|array $columnSpan = 'full';

    public ?int $dismissedBatchId = null;

    public bool $wasActive = false;

    #[On('cj-import-started')]
    public function onImportStarted(): void
    {
        $this->dismissedBatchId = null;
        $this->wasActive = true;
    }

    public function cancelBatch(): void
    {
        $batch = CjImportBatch::latest('id')->first();
        if (! $batch || ! $batch->isActive()) {
            return;
        }

        $batch->update([
            'status'      => 'cancelled',
            'finished_at' => now(),
        ]);

        $this->wasActive = false;
        $this->dispatch('$refresh')->to(ListStoreProducts::class);
        $this->dispatch('cj-import-completed');

        Notification::make()
            ->title('CJ Bulk Import Cancelled')
            ->warning()
            ->send();
    }

    public function dismissBatch(): void
    {
        $batch = CjImportBatch::latest('id')->first();
        if ($batch && ! $batch->isActive()) {
            $this->dismissedBatchId = $batch->id;
        }
    }

    protected function getViewData(): array
    {
        $batch = CjImportBatch::latest('id')->first();

        if (! $batch || ($this->dismissedBatchId === $batch->id && ! $batch->isActive())) {
            return ['batch' => null];
        }

        if ($batch->isActive()) {
            $this->wasActive = true;
        } elseif ($this->wasActive) {
            $this->wasActive = false;
            $this->dispatch('$refresh')->to(ListStoreProducts::class);
            $this->dispatch('cj-import-completed');

            if ($batch->status === 'completed') {
                $this->js('setTimeout(() => window.location.reload(), 600);');
            }
        }

        return [
            'batch' => $batch,
        ];
    }
}
