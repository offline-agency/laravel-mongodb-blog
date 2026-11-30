@php
    $anomalies = $summary['anomalies'] ?? null;
    $errors = $summary['errors'] ?? 0;
    $tone = $summary === null ? 'danger' : ($errors > 0 ? 'danger' : ($anomalies > 0 ? 'warning' : 'success'));
    $busy = fn (string $action) => 'wire:loading.attr="disabled" wire:target="run(\''.$action.'\')"';
@endphp
<div>
    <div class="d-flex flex-wrap align-items-center gap-2 mb-4">
        <h1 class="h3 mb-0 me-auto">Sync health</h1>
        <span class="badge rounded-pill text-bg-light border fw-normal px-3 py-2" data-sync-mode>
            <i class="fas {{ $backgroundSync ? 'fa-layer-group' : 'fa-bolt' }} me-1 text-primary"></i>
            {{ $backgroundSync ? 'Background sync, queue '.$queueConnection.($queueName !== 'default' ? '/'.$queueName : '') : 'Synchronous sync' }}
        </span>
    </div>

    {{-- the answer first: the analysis run when the page opened, or the last one run from here --}}
    <section class="sync-status sync-status-{{ $tone }} card border-0 shadow-sm mb-4" aria-live="polite" data-status="{{ $tone }}">
        <div class="card-body d-flex flex-wrap align-items-center gap-3 p-4">
            <div class="sync-status-icon" aria-hidden="true">
                <i class="fas {{ $tone === 'success' ? 'fa-check' : ($tone === 'warning' ? 'fa-link-slash' : 'fa-triangle-exclamation') }}"></i>
            </div>
            <div class="me-auto">
                <h2 class="h4 mb-1">
                    @if ($summary === null)
                        The analysis did not finish
                    @elseif ($errors > 0)
                        The analysis hit {{ $errors }} {{ Str::plural('error', $errors) }}
                    @elseif ($anomalies > 0)
                        {{ $anomalies }} {{ $anomalies === 1 ? 'copy is' : 'copies are' }} out of step
                    @else
                        Every copy matches its source
                    @endif
                </h2>
                <p class="mb-0 text-secondary">
                    @if ($summary === null)
                        <code>mongo-sync:analyse</code> exited with {{ $exitCode }}. Its output is below.
                    @elseif ($anomalies > 0)
                        A target is missing a copy, or holds one its source no longer links to. Repair rewrites the target from the source.
                    @else
                        Each embedded copy with a target was checked against the document on the other side.
                    @endif
                    @if ($analysedAt) Checked at {{ $analysedAt }}. @endif
                </p>
                @if (($summary['repairs'] ?? 0) > 0)
                    <p class="mb-0 mt-2 fw-semibold" data-repairs>
                        <i class="fas fa-hourglass-half me-1"></i>
                        {{ $summary['repairs'] }} repair {{ Str::plural('job', $summary['repairs']) }} queued. The copies change when the queue runs, then analyse again.
                    </p>
                @endif
            </div>
            <div class="d-flex gap-2">
                <button type="button" class="btn btn-outline-secondary" wire:click="run('analyse')" {!! $busy('analyse') !!}>
                    <span wire:loading wire:target="run('analyse')" class="spinner-border spinner-border-sm me-1" aria-hidden="true"></span>
                    Analyse again
                </button>
                @if ($anomalies > 0)
                    <button type="button" class="btn btn-warning" wire:click="run('fix')" wire:confirm="Rewrite the out-of-step copies from their source documents?" {!! $busy('fix') !!}>
                        <span wire:loading wire:target="run('fix')" class="spinner-border spinner-border-sm me-1" aria-hidden="true"></span>
                        Repair {{ $anomalies === 1 ? 'it' : 'them' }}
                    </button>
                @endif
            </div>
        </div>
    </section>

    <div class="row g-4 mb-4">
        <div class="col-xl-7">
            <section class="card border-0 shadow-sm h-100">
                <div class="card-body">
                    <h2 class="h5">Relationships</h2>
                    <p class="small text-secondary">Where each relationship keeps its copy. The analysis checks the ones with a copy on another model.</p>
                    <div class="table-responsive">
                        <table class="table table-sm align-middle mb-0 sync-map">
                            <thead>
                            <tr>
                                <th scope="col">Relationship</th>
                                <th scope="col">Type</th>
                                <th scope="col">Copy kept in</th>
                                <th scope="col" class="text-center">Checked</th>
                            </tr>
                            </thead>
                            @foreach ($map as $entry)
                                <tbody>
                                <tr class="sync-map-model">
                                    <th scope="rowgroup" colspan="4">
                                        {{ $entry['model'] }}
                                        <span class="fw-normal text-secondary small ms-1">{{ number_format($entry['documents']) }} {{ Str::plural('document', $entry['documents']) }}</span>
                                    </th>
                                </tr>
                                @foreach ($entry['relations'] as $relation)
                                    <tr>
                                        <td><code>{{ $relation['method'] }}</code></td>
                                        <td class="small">{{ $relation['type'] }}</td>
                                        <td class="small">{{ $relation['kept'] }}</td>
                                        <td class="text-center">
                                            @if ($relation['checked'])
                                                <i class="fas fa-circle-check text-success" title="Checked by mongo-sync:analyse"></i><span class="visually-hidden">checked</span>
                                            @else
                                                <span class="text-body-tertiary" title="Nothing to compare: no copy on another model">&ndash;</span><span class="visually-hidden">not applicable</span>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                                </tbody>
                            @endforeach
                        </table>
                    </div>
                </div>
            </section>
        </div>

        <div class="col-xl-5 d-flex flex-column gap-4">
            {{-- background queue: polls only while jobs are waiting or running --}}
            <section class="card border-0 shadow-sm" @if ($queue['pending'] + $queue['reserved'] > 0) wire:poll.2s @endif data-queue>
                <div class="card-body">
                    <h2 class="h5">Background queue</h2>
                    @if ($queue['readable'])
                        <div class="row text-center g-2 my-3">
                            @foreach ([['Waiting', $queue['pending'], 'primary'], ['Running', $queue['reserved'], 'info'], ['Failed', $queue['failed'], 'danger']] as [$label, $count, $color])
                                <div class="col">
                                    <div class="sync-count {{ $count > 0 ? 'text-'.$color : 'text-body-tertiary' }}">{{ $count }}</div>
                                    <div class="small text-secondary">{{ $label }}</div>
                                </div>
                            @endforeach
                        </div>
                        <p class="small mb-0">
                            @if ($queue['pending'] + $queue['reserved'] > 0)
                                <span class="spinner-grow spinner-grow-sm text-primary me-1" aria-hidden="true"></span>
                                {{ $queue['pending'] }} sync {{ Str::plural('job', $queue['pending']) }} waiting, the oldest queued {{ $queue['oldest'] }}.
                                A worker (<code>php artisan queue:work {{ $queue['connection'] }}</code>) processes {{ $queue['pending'] === 1 ? 'it' : 'them' }}. This panel refreshes every 2 seconds.
                            @else
                                Queue is empty: no target copy is waiting to be written.
                            @endif
                            @if ($queue['failed'] > 0)
                                <br>Retry failed jobs with <code>php artisan queue:retry all</code>.
                            @endif
                        </p>
                        @if ($queue['pending'] > 0)
                            <button type="button" class="btn btn-sm btn-primary mt-3" wire:click="run('work')" {!! $busy('work') !!}>
                                <span wire:loading wire:target="run('work')" class="spinner-border spinner-border-sm me-1" aria-hidden="true"></span>
                                Run queued jobs now
                            </button>
                            <span class="small text-secondary ms-2">at most 30 seconds</span>
                        @endif
                    @else
                        <p class="small mb-0">
                            The sync queue <code>{{ $queue['connection'] }}</code> is not stored in MongoDB, so its jobs cannot be counted here.
                        </p>
                    @endif
                    @unless ($backgroundSync)
                        <p class="small text-secondary mt-3 mb-0">
                            Target copies are written during the request. To queue them as <code>SyncTargetJob</code>s, set
                            <code>MONGO_AUTO_SYNC_BACKGROUND_SYNC=true</code>.
                        </p>
                    @endunless
                </div>
            </section>

            <section class="card border-0 shadow-sm">
                <div class="card-body">
                    <h2 class="h5 mb-3">Maintenance</h2>

                    <h3 class="h6 mb-1">Check</h3>
                    <p class="small text-secondary mb-2">Reads only.</p>
                    <div class="d-flex flex-wrap gap-2 mb-3">
                        <button type="button" class="btn btn-sm btn-outline-primary" wire:click="run('check-config')" {!! $busy('check-config') !!}>
                            <i class="fas fa-list-check me-1"></i> Check model configuration
                        </button>
                        <button type="button" class="btn btn-sm btn-outline-primary" wire:click="run('analyse')" {!! $busy('analyse') !!}>
                            <i class="fas fa-magnifying-glass me-1"></i> Analyse links
                        </button>
                    </div>

                    <h3 class="h6 mb-1">Repair</h3>
                    <p class="small text-secondary mb-2">Queues a job for each copy the analysis finds out of step, on the sync queue.</p>
                    <div class="mb-3">
                        <button type="button" class="btn btn-sm btn-outline-warning" wire:click="run('fix')" wire:confirm="Rewrite the out-of-step copies from their source documents?" {!! $busy('fix') !!}>
                            <i class="fas fa-wrench me-1"></i> Repair links
                        </button>
                    </div>

                    <h3 class="h6 mb-1">Re-sync a collection</h3>
                    <p class="small text-secondary mb-2">Queues one job per document, which rewrites all its copies. The jobs go to the sync queue even when target sync is synchronous.</p>
                    <div class="d-flex flex-wrap gap-2">
                        @foreach (['articles' => 'Articles', 'categories' => 'Categories', 'authors' => 'Authors', 'desks' => 'Desks'] as $key => $label)
                            <button type="button" class="btn btn-sm btn-outline-secondary" wire:click="run('sync-{{ $key }}')" {!! $busy('sync-'.$key) !!}>
                                <i class="fas fa-arrows-rotate me-1"></i> {{ $label }}
                            </button>
                        @endforeach
                    </div>
                </div>
            </section>
        </div>
    </div>

    {{-- the raw output of the last command --}}
    <section class="console card border-0 shadow-sm" aria-label="Command output">
        <div class="card-header d-flex flex-wrap align-items-center gap-2 border-0">
            <code class="console-command">$ php artisan {{ $ran }}</code>
            <span class="ms-auto small console-meta" wire:loading.remove>{{ $durationMs }} ms</span>
            <span class="badge {{ $exitCode === 0 ? 'text-bg-success' : 'text-bg-danger' }}" data-exit-code="{{ $exitCode }}" wire:loading.remove>exit {{ $exitCode }}</span>
            <span class="ms-auto small console-meta" wire:loading><span class="spinner-border spinner-border-sm me-1" aria-hidden="true"></span> Running</span>
        </div>
        <pre class="console-output card-body mb-0" wire:loading.class="opacity-50" data-output>{{ $output }}</pre>
    </section>
</div>
