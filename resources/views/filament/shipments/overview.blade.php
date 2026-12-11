{{-- Pengiriman (Prompt BB): status cards that filter the table, short tabs, Kendala pengiriman, Perlu ditindak.
     Every card and tab sets the page's activeTab, so the older tab rules (columns, actions, sort) keep working. --}}
<div class="jl-ship {{ count($tasks) ? 'has-tasks' : '' }}">
    <div class="jl-ship-main">
        <div class="jl-cards" role="list" aria-label="Ringkasan status kiriman"
            x-data x-init="$nextTick(() => { const a = $el.querySelector('.is-active'); if (a && $el.scrollWidth > $el.clientWidth) $el.scrollLeft = a.offsetLeft - 8 })">
            @foreach ($cards as $card)
                <button type="button" role="listitem" wire:click="$set('activeTab', @js($card['key']))"
                    @class(['jl-card', 'is-active' => $active === $card['key'], 'is-alert' => $card['alert'], 'is-zero' => $card['count'] === 0])
                    @if ($active === $card['key']) aria-current="true" @endif>
                    <span class="jl-card-count">{{ number_format($card['count'], 0, ',', '.') }}</span>
                    <span class="jl-card-label">{{ $card['label'] }}</span>
                </button>
            @endforeach
        </div>

        <div class="jl-seg" role="tablist" aria-label="Kelompok kiriman">
            @foreach ($groups as $group)
                <button type="button" role="tab" aria-selected="{{ $active === $group['key'] ? 'true' : 'false' }}"
                    wire:click="$set('activeTab', @js($group['key']))" @class(['jl-seg-btn', 'is-active' => $active === $group['key']])>
                    {{ $group['label'] }} <span class="jl-seg-count">{{ number_format($group['count'], 0, ',', '.') }}</span>
                </button>
            @endforeach
        </div>

        @if ($kendala)
            <div class="jl-kendala" aria-label="Kendala pengiriman">
                @foreach ($kendala as $k)
                    <button type="button" wire:click="$set('kendala', @js($kendalaActive === $k['key'] ? null : $k['key']))"
                        @class(['jl-kendala-card', 'is-active' => $kendalaActive === $k['key'], 'is-alert' => $k['key'] === 'butuh' && $k['count'] > 0])>
                        <span class="jl-card-count">{{ $k['count'] }}</span>
                        <span class="jl-card-label">{{ $k['label'] }}</span>
                    </button>
                @endforeach
                <button type="button" wire:click="$toggle('minTwoAttempts')" @class(['jl-chip', 'is-active' => $minTwo]) aria-pressed="{{ $minTwo ? 'true' : 'false' }}">
                    @if ($minTwo)<x-filament::icon icon="heroicon-m-check" class="h-4 w-4" />@endif
                    Min. 2x percobaan antar
                </button>
            </div>
        @endif
    </div>

    @if (count($tasks))
        @include('filament.shipments.tasks', ['tasks' => $tasks])
    @endif
</div>
