<x-filament-panels::page>
    @php
        $stages = $this->getStages();
        $leadsByStage = $this->getLeadsByStage();
        $summaries = $this->getStageSummaries();
    @endphp

    <style>
        .crm-kanban { display: grid; gap: 1rem; overflow-x: auto; }
        .crm-kanban-col {
            background: rgba(0,0,0,0.04);
            border-radius: 0.75rem;
            padding: 0.75rem;
            min-height: 200px;
        }
        html.dark .crm-kanban-col { background: rgba(255,255,255,0.04); }
        .crm-kanban-col-head {
            display: flex; justify-content: space-between; align-items: flex-start;
            margin-bottom: 0.75rem;
        }
        .crm-kanban-col-title { font-weight: 600; font-size: 0.875rem; }
        .crm-kanban-col-meta { text-align: right; font-size: 0.75rem; color: #6b7280; line-height: 1.2; }
        .crm-kanban-col-total { font-size: 0.65rem; color: #9ca3af; margin-top: 0.125rem; }
        .crm-kanban-more {
            display: block; width: 100%; margin-top: 0.5rem; padding: 0.375rem;
            font-size: 0.75rem; color: #05b3a9; background: transparent;
            border: 1px dashed rgba(5,179,169,0.4); border-radius: 0.375rem; cursor: pointer;
        }
        .crm-kanban-more:hover { background: rgba(5,179,169,0.06); }
        .crm-kanban-list { display: flex; flex-direction: column; gap: 0.5rem; min-height: 60px; }
        .crm-kanban-card {
            position: relative;
            background: #fff;
            border: 1px solid rgba(0,0,0,0.06);
            border-radius: 0.5rem;
            padding: 0.625rem 0.75rem;
            cursor: grab;
            transition: box-shadow 120ms ease, transform 120ms ease;
        }
        html.dark .crm-kanban-card { background: rgb(31,41,55); border-color: rgba(255,255,255,0.08); }
        .crm-kanban-card:hover { box-shadow: 0 4px 10px rgba(0,0,0,0.08); }
        .crm-kanban-card-link { display: block; text-decoration: none; color: inherit; }
        .crm-kanban-card-id { font-size: 0.7rem; font-weight: 600; color: #6b7280; }
        .crm-kanban-card-title { font-size: 0.875rem; font-weight: 500; margin-top: 0.125rem; }
        .crm-kanban-card-amount { font-size: 0.7rem; color: #6b7280; margin-top: 0.25rem; }
        .crm-kanban-actions {
            position: absolute; top: 0.375rem; right: 0.375rem;
            display: flex; gap: 0.25rem;
            opacity: 0; transition: opacity 120ms ease;
        }
        .crm-kanban-card:hover .crm-kanban-actions { opacity: 1; }
        .crm-kanban-btn {
            font-size: 0.65rem; padding: 0.15rem 0.4rem;
            border-radius: 0.25rem; border: 0; cursor: pointer;
            color: #fff;
        }
        .crm-kanban-btn-primary { background: #05b3a9; }
        .crm-kanban-btn-primary:hover { background: #047d75; }
        .crm-kanban-empty { color: #6b7280; font-size: 0.875rem; text-align: center; padding: 3rem 1rem; grid-column: 1 / -1; }
    </style>

    <div style="display:flex; align-items:center; gap:0.75rem; margin-bottom:1rem;">
        <label style="font-size:0.75rem; color:#6b7280;">Owner</label>
        @if ($this->ownerSearchEnabled())
            <input type="search" wire:model.live.debounce.300ms="ownerSearch" placeholder="Search owners…" autocomplete="off"
                   style="font-size:0.875rem; padding:0.375rem 0.5rem; border-radius:0.375rem; border:1px solid #d1d5db; background:#fff;">
        @endif
        <select wire:model.live="ownerFilter"
                style="font-size:0.875rem; padding:0.375rem 0.5rem; border-radius:0.375rem; border:1px solid #d1d5db; background:#fff;">
            <option value="">Everyone</option>
            @foreach ($this->getOwners() as $id => $name)
                <option value="{{ $id }}">{{ $name }}</option>
            @endforeach
        </select>
    </div>

    <div
        x-data="{
            initSortables() {
                if (typeof window.Sortable === 'undefined') return;
                this.$refs.board.querySelectorAll('[data-kanban-column]').forEach(col => {
                    new window.Sortable(col, {
                        group: 'crm-leads',
                        animation: 150,
                        ghostClass: 'opacity-50',
                        onEnd: (evt) => {
                            const stageId = evt.to.getAttribute('data-stage-id');
                            const leadId  = evt.item.getAttribute('data-lead-id');
                            if (stageId && leadId && evt.from !== evt.to) {
                                $wire.moveLead(leadId, parseInt(stageId));
                            }
                        },
                    });
                });
            },
        }"
        x-init="
            if (typeof window.Sortable === 'undefined') {
                const s = document.createElement('script');
                s.src = 'https://cdn.jsdelivr.net/npm/sortablejs@1.15.2/Sortable.min.js';
                s.onload = () => initSortables();
                document.head.appendChild(s);
            } else {
                initSortables();
            }
        "
    >
        <div x-ref="board" class="crm-kanban"
             style="grid-template-columns: repeat({{ max($stages->count(), 1) }}, minmax(260px, 1fr));">
            @forelse ($stages as $stage)
                @php
                    $stageLeads = $leadsByStage[$stage->id] ?? collect();
                    $summary = $summaries[$stage->id] ?? ['count' => 0, 'totals' => [], 'hasMore' => false];
                @endphp
                <div class="crm-kanban-col" wire:key="stage-{{ $stage->id }}">
                    <div class="crm-kanban-col-head">
                        <div class="crm-kanban-col-title">{{ $stage->name }}</div>
                        <div class="crm-kanban-col-meta">
                            <div>{{ $summary['count'] }}</div>
                            {{-- One line per currency, as core 2.7.0's board header. --}}
                            @foreach ($summary['totals'] as $total)
                                <div class="crm-kanban-col-total">{{ $total }}</div>
                            @endforeach
                        </div>
                    </div>
                    <div data-kanban-column data-stage-id="{{ $stage->id }}" class="crm-kanban-list">
                        @foreach ($stageLeads as $lead)
                            <div data-lead-id="{{ $lead->external_id }}" wire:key="lead-{{ $lead->external_id }}" class="crm-kanban-card">
                                @if (\VentureDrake\LaravelCrmFilament\Resources\Leads\LeadResource::canConvert($lead))
                                    <div class="crm-kanban-actions">
                                        <button type="button"
                                                wire:click.stop="convertToDeal('{{ $lead->external_id }}')"
                                                wire:confirm="Convert this lead into a deal?"
                                                class="crm-kanban-btn crm-kanban-btn-primary"
                                                title="Convert to deal">Convert</button>
                                    </div>
                                @endif
                                <a href="{{ \VentureDrake\LaravelCrmFilament\Resources\Leads\LeadResource::getUrl('edit', ['record' => $lead]) }}"
                                   class="crm-kanban-card-link">
                                    <div class="crm-kanban-card-id">{{ $lead->lead_id }}</div>
                                    <div class="crm-kanban-card-title">{{ $lead->title }}</div>
                                    @if ($lead->amount)
                                        <div class="crm-kanban-card-amount">
                                            {{ \VentureDrake\LaravelCrmFilament\Support\MoneyForm::display($lead->amount, $lead->currency) }}
                                        </div>
                                    @endif
                                </a>
                            </div>
                        @endforeach
                    </div>
                    @if ($summary['hasMore'])
                        {{-- Outside the sortable list, so it is never dragged as a card. --}}
                        <button type="button" class="crm-kanban-more"
                                wire:click="loadMore({{ $stage->id }})"
                                wire:loading.attr="disabled"
                                wire:target="loadMore({{ $stage->id }})">
                            {{ ucfirst(__('laravel-crm::lang.load_more')) }}
                        </button>
                    @endif
                </div>
            @empty
                <div class="crm-kanban-empty">
                    No pipeline stages configured for Leads.
                    <a style="color:#05b3a9;" href="{{ \VentureDrake\LaravelCrmFilament\Resources\Pipelines\PipelineResource::getUrl('index') }}">
                        Configure pipelines
                    </a>.
                </div>
            @endforelse
        </div>
    </div>
</x-filament-panels::page>
