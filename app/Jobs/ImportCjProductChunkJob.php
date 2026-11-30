<?php

namespace App\Jobs;

use App\Models\CjImportBatch;
use App\Services\CjDropshippingService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class ImportCjProductChunkJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public int $timeout = 120;

    private int $handledInAttempt = 0;

    /**
     * @param  array<int, string>  $pids
     */
    public function __construct(
        public readonly int $batchId,
        public readonly array $pids,
    ) {}

    public function handle(CjDropshippingService $cjService): void
    {
        $batch = CjImportBatch::find($this->batchId);
        if (! $batch || $batch->isCancelled()) {
            return;
        }

        $this->handledInAttempt = 0;

        foreach ($this->pids as $pid) {
            if (CjImportBatch::whereKey($this->batchId)->value('status') === 'cancelled') {
                return;
            }

            CjImportBatch::whereKey($this->batchId)->update([
                'current_product_pid' => $pid,
            ]);

            try {
                $result = $cjService->importProductByPidWithResult(
                    $pid,
                    (float) $batch->markup_percent,
                    $batch->duplicate_mode
                );
                $batch->recordItemOutcome($result['action'], $pid);
            } catch (\Throwable $e) {
                Log::warning('CJ bulk import product failed', [
                    'batch_id' => $this->batchId,
                    'pid'      => $pid,
                    'error'    => $e->getMessage(),
                ]);
                $batch->recordItemOutcome('failed', $pid, $e->getMessage());
            }

            $this->handledInAttempt++;
        }
    }

    public function failed(\Throwable $e): void
    {
        $batch = CjImportBatch::find($this->batchId);
        if (! $batch || $batch->isCancelled()) {
            return;
        }

        $remainingPids = array_slice($this->pids, $this->handledInAttempt);
        foreach ($remainingPids as $pid) {
            $batch->recordItemOutcome('failed', $pid, $e->getMessage());
        }
    }
}
