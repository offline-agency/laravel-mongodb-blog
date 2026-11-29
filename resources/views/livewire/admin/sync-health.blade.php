<div class="row g-4">
    <div class="col-lg-5">
        <div class="card border-0 shadow-sm mb-4">
            <div class="card-body">
                <h2 class="h6">Configuration</h2>
                <dl class="row small mb-0">
                    <dt class="col-6">Target sync</dt>
                    <dd class="col-6" data-sync-mode>{{ $backgroundSync ? 'background (queued)' : 'synchronous' }}</dd>
                    <dt class="col-6">Queue connection</dt>
                    <dd class="col-6">{{ $queueConnection }}</dd>
                    <dt class="col-6">Queue name</dt>
                    <dd class="col-6">{{ $queueName }}</dd>
                </dl>
                <p class="small text-secondary mt-3 mb-0">
                    Set <code>MONGO_AUTO_SYNC_BACKGROUND_SYNC=true</code> to move target writes to <code>SyncTargetJob</code>
                    and run <code>php artisan queue:work</code>.
                </p>
            </div>
        </div>

        <div class="card border-0 shadow-sm">
            <div class="card-body d-grid gap-2">
                <button type="button" class="btn btn-outline-primary text-start" wire:click="run('check-config')">
                    <i class="fas fa-fw fa-list-check me-1"></i> Check model configuration
                </button>
                <button type="button" class="btn btn-outline-primary text-start" wire:click="run('analyse')">
                    <i class="fas fa-fw fa-magnifying-glass me-1"></i> Analyse references
                </button>
                <button type="button" class="btn btn-outline-warning text-start" wire:click="run('fix')">
                    <i class="fas fa-fw fa-wrench me-1"></i> Repair missing back references
                </button>
                <button type="button" class="btn btn-outline-secondary text-start" wire:click="run('sync-articles')">
                    <i class="fas fa-fw fa-arrows-rotate me-1"></i> Re-sync every article
                </button>
                <button type="button" class="btn btn-outline-secondary text-start" wire:click="run('sync-categories')">
                    <i class="fas fa-fw fa-arrows-rotate me-1"></i> Re-sync every category
                </button>
            </div>
        </div>
    </div>

    <div class="col-lg-7">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-header bg-white">
                @if ($ran)
                    <code>php artisan {{ $ran }}</code>
                    <span class="badge float-end {{ $exitCode === 0 ? 'text-bg-success' : 'text-bg-danger' }}" data-exit-code="{{ $exitCode }}">exit {{ $exitCode }}</span>
                @else
                    <span class="text-secondary">Run a command to see its output.</span>
                @endif
            </div>
            <div class="card-body">
                <div wire:loading class="spinner-border spinner-border-sm" aria-hidden="true"></div>
                <pre class="small mb-0 text-wrap" wire:loading.remove data-output>{{ $output }}</pre>
            </div>
        </div>
    </div>
</div>
