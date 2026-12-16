<?php

namespace App\Filament\Resources\WorkOrders\Pages;

use App\Filament\Resources\WorkOrderResource;
use App\Models\WorkOrderDraft;
use App\Services\Workshop\DraftDecision;
use App\Services\Workshop\WorkOrderActor;
use App\Services\Workshop\WorkOrderDraftService;
use App\Services\Workshop\WorkOrderException;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Page;
use Illuminate\Support\Facades\Auth;

/**
 * Vista previa de una propuesta (panel interno) y decisión explícita:
 * abrir la orden (no la finaliza), corregir o cancelar. Si el taller ya
 * tiene órdenes abiertas de esa placa, solo se ofrece «Abrir otra orden». La página
 * guarda la versión que mostró: si la propuesta cambió, no se aprueba.
 */
class ReviewWorkOrderDraft extends Page
{
    protected static string $resource = WorkOrderResource::class;

    protected string $view = 'filament.resources.work-orders.review-draft';

    protected static ?string $title = 'Vista previa de la orden';

    public int $draftId;

    public int $version;

    public function mount(int|string $draft): void
    {
        // BelongsToStore: un usuario de taller solo ve propuestas de su taller.
        $model = WorkOrderDraft::query()->opening()->findOrFail($draft);
        $this->draftId = $model->id;
        $this->version = $model->version;
    }

    public function getDraft(): WorkOrderDraft
    {
        return WorkOrderDraft::query()->opening()->findOrFail($this->draftId);
    }

    public function getPreview(): string
    {
        return app(WorkOrderDraftService::class)->previewText($this->getDraft());
    }

    protected function getHeaderActions(): array
    {
        // Solo propuestas creadas en el panel (las de WhatsApp las decide su mecánico).
        $open = fn () => $this->getDraft()->isActive() && $this->getDraft()->status === WorkOrderDraft::PROPOSED && $this->getDraft()->channel === \App\Models\WorkOrder::SOURCE_PANEL;

        return [
            Action::make('approve')
                ->label('Abrir orden')
                ->color('success')
                ->requiresConfirmation()
                ->modalDescription('Se abre la orden; se finaliza después con una acción explícita. El informe NO se envía: solo se envía con la orden finalizada.')
                ->visible(fn () => $open() && !$this->hasOpenOrders())
                ->action(fn () => $this->approve()),
            Action::make('approve_another')
                ->label('Abrir otra orden')
                ->color('warning')
                ->requiresConfirmation()
                ->modalDescription(fn () => 'Ya hay órdenes abiertas de esta placa (' . app(WorkOrderDraftService::class)->openOrdersFor($this->getDraft())->map(fn ($o) => "#{$o->id}")->implode(', ') . '). Ábrela solo si es otra intervención.')
                ->visible(fn () => $open() && $this->hasOpenOrders())
                ->action(fn () => $this->approve(openAnother: true)),
            Action::make('correct')
                ->label('Corregir')
                ->color('gray')
                ->visible($open)
                ->url(fn () => WorkOrderResource::getUrl('create', ['draft' => $this->draftId])),
            Action::make('reject')
                ->label('Cancelar propuesta')
                ->color('danger')
                ->requiresConfirmation()
                ->visible(fn () => $this->getDraft()->isActive() && $this->getDraft()->channel === \App\Models\WorkOrder::SOURCE_PANEL)
                ->action(function () {
                    $this->run(fn ($service, $draft, $actor) => $service->reject($draft, $this->version, $actor));
                    Notification::make()->title('Propuesta cancelada. No se registró ninguna orden.')->send();
                    $this->redirect(WorkOrderResource::getUrl('index'));
                }),
        ];
    }

    private function hasOpenOrders(): bool
    {
        return app(WorkOrderDraftService::class)->openOrdersFor($this->getDraft())->isNotEmpty();
    }

    private function approve(bool $openAnother = false): void
    {
        $decision = $this->run(fn ($service, $draft, $actor) => $service->approve($draft, $this->version, $actor, $openAnother));

        if (!$decision) {
            return;
        }

        Notification::make()
            ->title($decision->code === DraftDecision::ALREADY_APPROVED ? 'Esta propuesta ya estaba registrada' : "Orden #{$decision->order->id} abierta")
            ->body($decision->report?->message())
            ->success()
            ->send();

        $this->redirect(WorkOrderResource::getUrl('view', ['record' => $decision->order]));
    }

    private function run(\Closure $callback): ?DraftDecision
    {
        $draft = $this->getDraft();

        try {
            return $callback(app(WorkOrderDraftService::class), $draft, WorkOrderActor::panel($draft->store, Auth::user()));
        } catch (WorkOrderException $e) {
            if ($e->errorCode === 'stale_version') {
                // Se muestra la versión vigente; hay que aprobarla de nuevo.
                $this->version = $this->getDraft()->version;
            }

            Notification::make()->title($e->getMessage())->danger()->send();

            return null;
        }
    }
}
