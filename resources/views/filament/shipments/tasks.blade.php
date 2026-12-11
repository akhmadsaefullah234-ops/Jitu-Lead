{{-- "Perlu ditindak" (App\Shipping\Shipments\ShippingTasks::rows()): Pengiriman page and Dasbor. Rows of 0 are not passed. --}}
<section class="jl-tasks" aria-label="Perlu ditindak">
    <header class="jl-tasks-head">
        <x-filament::icon icon="heroicon-o-bell-alert" class="h-5 w-5" />
        <span>Perlu ditindak</span>
    </header>
    @if (count($tasks) === 0)
        <p class="jl-tasks-empty">Tidak ada yang menunggu tindakan.</p>
    @else
        <ul>
            @foreach ($tasks as $task)
                <li>
                    <a href="{{ $task['url'] }}" wire:navigate class="jl-task jl-tone-{{ $task['tone'] }}">
                        <span class="jl-task-label">{{ $task['label'] }}</span>
                        <span class="jl-task-count">{{ number_format($task['count'], 0, ',', '.') }}</span>
                        <x-filament::icon icon="heroicon-m-chevron-right" class="h-4 w-4 jl-task-go" />
                    </a>
                    {{-- Prompt BC: the oldest waiting proofs, each with "Pembayaran diterima" (the host's confirmPaymentAction). --}}
                    @if (($task['leads'] ?? []) !== [] && method_exists($this, 'confirmPaymentAction'))
                        <ul class="jl-task-leads">
                            @foreach ($task['leads'] as $lead)
                                <li wire:key="jl-proof-{{ $lead['id'] }}">
                                    <a href="{{ $lead['url'] }}" wire:navigate class="jl-task-lead">{{ $lead['name'] }}</a>
                                    {{ ($this->confirmPaymentAction)(['lead' => $lead['id']]) }}
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </li>
            @endforeach
        </ul>
    @endif
</section>
