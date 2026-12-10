<x-filament-panels::page>
    @php($draft = $this->getDraft())

    <x-filament::section>
        <x-slot name="heading">Propuesta {{ $draft->id }} · versión {{ $this->version }}</x-slot>
        <x-slot name="description">
            @switch($draft->status)
                @case(\App\Models\WorkOrderDraft::PROPOSED)
                    @if ($draft->isActive())
                        Todavía no es una orden: revisa los datos y apruébalos. Vence {{ $draft->expires_at->diffForHumans() }}.
                    @else
                        Esta propuesta venció sin aprobarse.
                    @endif
                    @break
                @case(\App\Models\WorkOrderDraft::APPROVED)
                    Aprobada: orden #{{ $draft->work_order_id }}.
                    @break
                @default
                    Esta propuesta ya no está activa ({{ $draft->status }}).
            @endswitch
        </x-slot>

        <div class="whitespace-pre-line text-sm leading-6">{{ $this->getPreview() }}</div>
    </x-filament::section>
</x-filament-panels::page>
