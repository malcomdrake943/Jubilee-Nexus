<x-filament-widgets::widget>
    @if($batch)
        @php
            $percent = $batch->progressPercent();
            $isActive = $batch->isActive();
            $statusLabel = match ($batch->status) {
                'queued'      => 'Queued',
                'discovering' => 'Scanning CJ "My Products"...',
                'processing'  => 'Importing Products...',
                'completed'   => 'Completed',
                'cancelled'   => 'Cancelled',
                'failed'      => 'Failed',
                default       => ucfirst($batch->status),
            };
            $badgeColor = match ($batch->status) {
                'completed' => 'success',
                'failed'    => 'danger',
                'cancelled' => 'warning',
                default     => 'info',
            };
            $fillColor = match ($batch->status) {
                'completed' => '#10b981',
                'failed'    => '#ef4444',
                'cancelled' => '#f59e0b',
                default     => '#d97706',
            };
            $modeLabel = $batch->duplicate_mode === \App\Models\CjImportBatch::MODE_SKIP
                ? 'Skip Existing'
                : 'Update & Preserve Custom Prices';
            $isStalledInQueue = $batch->status === 'queued' && $batch->created_at?->lt(now()->subSeconds(15));
        @endphp

        <style>
            .cj-import-header { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 0.75rem; margin-bottom: 0.9rem; }
            .cj-import-meta { display: flex; flex-wrap: wrap; align-items: center; gap: 0.5rem; }
            .cj-import-title { font-size: 0.9rem; font-weight: 600; color: #111827; }
            .cj-import-sub { font-size: 0.75rem; color: #6b7280; }
            .cj-import-actions { display: flex; align-items: center; gap: 0.625rem; }
            .cj-import-counter { font-size: 0.875rem; font-weight: 700; font-variant-numeric: tabular-nums; color: #111827; }
            .cj-progress-track { width: 100%; height: 0.75rem; border-radius: 9999px; background: #e5e7eb; overflow: hidden; margin-bottom: 1rem; }
            .cj-progress-fill { height: 100%; border-radius: 9999px; transition: width 0.35s ease; }
            .cj-stats-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 0.75rem; }
            @media (min-width: 640px) { .cj-stats-grid { grid-template-columns: repeat(4, minmax(0, 1fr)); } }
            .cj-stat-card { border-radius: 0.5rem; padding: 0.625rem 0.75rem; border: 1px solid #e5e7eb; background: #f9fafb; }
            .cj-stat-card--imported { border-color: #a7f3d0; background: #ecfdf5; }
            .cj-stat-card--updated { border-color: #bae6fd; background: #f0f9ff; }
            .cj-stat-card--skipped { border-color: #fde68a; background: #fffbeb; }
            .cj-stat-card--failed { border-color: #fecaca; background: #fef2f2; }
            .cj-stat-label { font-size: 0.75rem; color: #4b5563; }
            .cj-stat-value { font-size: 1.05rem; font-weight: 700; font-variant-numeric: tabular-nums; margin-top: 0.125rem; color: #111827; }
            .cj-stat-card--imported .cj-stat-value { color: #047857; }
            .cj-stat-card--updated .cj-stat-value { color: #0369a1; }
            .cj-stat-card--skipped .cj-stat-value { color: #b45309; }
            .cj-stat-card--failed .cj-stat-value { color: #b91c1c; }
            .cj-alert { margin-top: 0.75rem; border-radius: 0.5rem; padding: 0.625rem 0.75rem; font-size: 0.75rem; }
            .cj-alert--warn { border: 1px solid #fde68a; background: #fffbeb; color: #92400e; }
            .cj-alert--err { border: 1px solid #fecaca; background: #fef2f2; color: #b91c1c; }
            html.dark .cj-import-title, html.dark .cj-import-counter { color: #f9fafb; }
            html.dark .cj-import-sub { color: #9ca3af; }
            html.dark .cj-progress-track { background: #1f2937; }
            html.dark .cj-stat-card { border-color: #374151; background: rgba(31, 41, 55, 0.7); }
            html.dark .cj-stat-label { color: #d1d5db; }
            html.dark .cj-stat-value { color: #f9fafb; }
            html.dark .cj-stat-card--imported { border-color: rgba(16, 185, 129, 0.35); background: rgba(6, 78, 59, 0.28); }
            html.dark .cj-stat-card--imported .cj-stat-value { color: #6ee7b7; }
            html.dark .cj-stat-card--updated { border-color: rgba(14, 165, 233, 0.35); background: rgba(12, 74, 110, 0.28); }
            html.dark .cj-stat-card--updated .cj-stat-value { color: #7dd3fc; }
            html.dark .cj-stat-card--skipped { border-color: rgba(245, 158, 11, 0.35); background: rgba(120, 53, 15, 0.28); }
            html.dark .cj-stat-card--skipped .cj-stat-value { color: #fcd34d; }
            html.dark .cj-stat-card--failed { border-color: rgba(239, 68, 68, 0.35); background: rgba(127, 29, 29, 0.28); }
            html.dark .cj-stat-card--failed .cj-stat-value { color: #fca5a5; }
            html.dark .cj-alert--warn { border-color: rgba(245, 158, 11, 0.35); background: rgba(120, 53, 15, 0.3); color: #fde68a; }
            html.dark .cj-alert--err { border-color: rgba(239, 68, 68, 0.35); background: rgba(127, 29, 29, 0.3); color: #fecaca; }
        </style>

        <div @if($isActive) wire:poll.3s @endif>
            <x-filament::section>
                <div class="cj-import-header">
                    <div class="cj-import-meta">
                        <x-filament::badge :color="$badgeColor">
                            {{ $statusLabel }}
                        </x-filament::badge>
                        <span class="cj-import-title">
                            CJ Bulk Import #{{ $batch->id }}
                        </span>
                        <span class="cj-import-sub">
                            Mode: {{ $modeLabel }}
                        </span>
                    </div>

                    <div class="cj-import-actions">
                        <span class="cj-import-counter">
                            {{ $batch->processed_count }} / {{ $batch->total_products }} ({{ $percent }}%)
                        </span>

                        @if($isActive)
                            <x-filament::button size="xs" color="danger" wire:click="cancelBatch">
                                Cancel Import
                            </x-filament::button>
                        @else
                            <x-filament::button size="xs" color="gray" wire:click="dismissBatch">
                                Dismiss
                            </x-filament::button>
                        @endif
                    </div>
                </div>

                <!-- Progress Bar -->
                <div class="cj-progress-track" role="progressbar" aria-valuenow="{{ $percent }}" aria-valuemin="0" aria-valuemax="100">
                    <div class="cj-progress-fill {{ $isActive ? 'animate-pulse' : '' }}"
                         style="width: {{ $percent }}%; background-color: {{ $fillColor }};"></div>
                </div>

                <!-- Counters Grid -->
                <div class="cj-stats-grid">
                    <div class="cj-stat-card cj-stat-card--imported">
                        <div class="cj-stat-label">Imported (New)</div>
                        <div class="cj-stat-value">{{ $batch->imported_count }}</div>
                    </div>
                    <div class="cj-stat-card cj-stat-card--updated">
                        <div class="cj-stat-label">Updated</div>
                        <div class="cj-stat-value">{{ $batch->updated_count }}</div>
                    </div>
                    <div class="cj-stat-card cj-stat-card--skipped">
                        <div class="cj-stat-label">Skipped (Duplicates)</div>
                        <div class="cj-stat-value">{{ $batch->skipped_count }}</div>
                    </div>
                    <div class="cj-stat-card cj-stat-card--failed">
                        <div class="cj-stat-label">Failed</div>
                        <div class="cj-stat-value">{{ $batch->failed_count }}</div>
                    </div>
                </div>

                @if($batch->status === 'processing' && filled($batch->current_product_pid))
                    <p class="cj-import-sub" style="margin-top: 0.75rem;">
                        Currently syncing CJ PID: <code>{{ $batch->current_product_pid }}</code>
                    </p>
                @endif

                @if($isStalledInQueue)
                    <div class="cj-alert cj-alert--warn">
                        Job is still queued. Make sure the background worker is running on the server:
                        <code>php artisan queue:work</code>
                    </div>
                @endif

                @if(filled($batch->error_message))
                    <div class="cj-alert cj-alert--err">
                        <strong>Batch Error:</strong> {{ $batch->error_message }}
                    </div>
                @endif

                @if(! empty($batch->failed_items))
                    <details class="cj-alert cj-alert--err">
                        <summary style="cursor: pointer; font-weight: 600;">View failed item details ({{ count($batch->failed_items) }})</summary>
                        <ul style="margin-top: 0.5rem; max-height: 9rem; overflow-y: auto; list-style: disc; padding-left: 1.25rem;">
                            @foreach($batch->failed_items as $fail)
                                <li><code>{{ $fail['pid'] ?? 'N/A' }}</code>: {{ $fail['error'] ?? 'Unknown error' }}</li>
                            @endforeach
                        </ul>
                    </details>
                @endif
            </x-filament::section>
        </div>
    @endif
</x-filament-widgets::widget>
