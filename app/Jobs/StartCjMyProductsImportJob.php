<?php

namespace App\Jobs;

use App\Models\CjImportBatch;
use App\Models\StoreProduct;
use App\Services\CjDropshippingService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class StartCjMyProductsImportJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public int $timeout = 300;

    private const MAX_DISCOVERY_PAGES = 100;

    private const CHUNK_SIZE = 10;

    public function __construct(
        public readonly int $batchId,
    ) {}

    public function handle(CjDropshippingService $cjService): void
    {
        $batch = CjImportBatch::find($this->batchId);
        if (! $batch || $batch->isCancelled()) {
            return;
        }

        $batch->update([
            'status'     => 'discovering',
            'started_at' => $batch->started_at ?? now(),
        ]);

        $collectedPids = [];
        $seen = [];
        $page = 1;
        $maxItems = $batch->max_items;

        while ($page <= self::MAX_DISCOVERY_PAGES) {
            if ($this->wasCancelled()) {
                return;
            }

            $pageResult = $cjService->getMyProductsPage((string) ($batch->keyword ?? ''), $page, 100);
            $items = $pageResult['items'];

            if (empty($items)) {
                break;
            }

            foreach ($items as $item) {
                $pid = trim((string) ($item['productId'] ?? $item['pid'] ?? ''));
                if ($pid === '' || isset($seen[$pid])) {
                    continue;
                }

                $seen[$pid] = true;
                $collectedPids[] = $pid;

                if ($maxItems !== null && count($collectedPids) >= $maxItems) {
                    break 2;
                }
            }

            $totalPages = $pageResult['total_pages'];
            if ($totalPages > 0 && $page >= $totalPages) {
                break;
            }

            if (count($items) < $pageResult['page_size']) {
                break;
            }

            $page++;
        }

        if ($this->wasCancelled()) {
            return;
        }

        if (empty($collectedPids)) {
            $batch->update([
                'status'         => 'completed',
                'total_products' => 0,
                'finished_at'    => now(),
            ]);

            return;
        }

        $totalProducts = count($collectedPids);
        $pidsToProcess = $collectedPids;
        $preSkipped = 0;

        if ($batch->duplicate_mode === CjImportBatch::MODE_SKIP) {
            $existingPids = StoreProduct::whereIn('cj_pid', $collectedPids)
                ->pluck('cj_pid')
                ->all();

            if (! empty($existingPids)) {
                $preSkipped = count($existingPids);
                $pidsToProcess = array_values(array_diff($collectedPids, $existingPids));
            }
        }

        if (empty($pidsToProcess)) {
            $batch->update([
                'status'          => 'completed',
                'total_products'  => $totalProducts,
                'processed_count' => $preSkipped,
                'skipped_count'   => $preSkipped,
                'finished_at'     => now(),
            ]);

            return;
        }

        $batch->update([
            'status'          => 'processing',
            'total_products'  => $totalProducts,
            'processed_count' => $preSkipped,
            'skipped_count'   => $preSkipped,
        ]);

        foreach (array_chunk($pidsToProcess, self::CHUNK_SIZE) as $chunk) {
            ImportCjProductChunkJob::dispatch($batch->id, $chunk);
        }
    }

    public function failed(\Throwable $e): void
    {
        $batch = CjImportBatch::find($this->batchId);
        if ($batch && ! $batch->isCancelled()) {
            $batch->update([
                'status'        => 'failed',
                'error_message' => mb_substr($e->getMessage(), 0, 1000),
                'finished_at'   => now(),
            ]);
        }
    }

    private function wasCancelled(): bool
    {
        return CjImportBatch::whereKey($this->batchId)->value('status') === 'cancelled';
    }
}
