<x-filament-widgets::widget class="jl-widget-tasks">
    @include('filament.shipments.tasks', ['tasks' => $tasks])
    <x-filament-actions::modals />
</x-filament-widgets::widget>
