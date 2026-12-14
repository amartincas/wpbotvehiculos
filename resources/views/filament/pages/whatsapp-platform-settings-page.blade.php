<x-filament-panels::page>
    <form wire:submit="saveWhatsApp" class="flex flex-col gap-4">
        {{ $this->whatsappForm }}

        <div>
            <x-filament::button type="submit" icon="heroicon-m-check">
                Validar y guardar WhatsApp
            </x-filament::button>
        </div>
    </form>

    <form wire:submit="saveAi" class="flex flex-col gap-4">
        {{ $this->aiForm }}

        <div>
            <x-filament::button type="submit" icon="heroicon-m-check">
                Validar y guardar IA
            </x-filament::button>
        </div>
    </form>

    <form wire:submit="saveWorkshops" class="flex flex-col gap-4">
        {{ $this->workshopsForm }}

        <div>
            <x-filament::button type="submit" icon="heroicon-m-check">
                Guardar instrucciones de pago
            </x-filament::button>
        </div>
    </form>

    <x-filament::section heading="Historial de cambios" description="Quién cambió qué campos y cuándo. Los valores nunca se registran." collapsible collapsed>
        @php($changes = $this->getRecentChanges())

        @if ($changes->isEmpty())
            <p class="text-sm text-gray-500 dark:text-gray-400">Sin cambios registrados.</p>
        @else
            <ul class="divide-y divide-gray-200 text-sm dark:divide-white/10">
                @foreach ($changes as $change)
                    <li class="py-2">
                        <span class="font-medium">{{ ['ai' => 'IA', 'workshops' => 'Registro de talleres'][$change->section] ?? 'WhatsApp' }}</span>
                        · {{ $change->action === 'reset' ? 'vuelta al .env' : 'guardado' }}
                        · {{ implode(', ', $change->changed_fields ?? []) ?: '—' }}
                        · {{ $change->user?->name ?? 'usuario eliminado' }}
                        · <span class="text-gray-500 dark:text-gray-400">{{ $change->created_at?->format('Y-m-d H:i') }}</span>
                    </li>
                @endforeach
            </ul>
        @endif
    </x-filament::section>
</x-filament-panels::page>
