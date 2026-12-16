<?php

/*
 * Comunicaciones comerciales separadas de las operativas: autorización
 * comercial independiente y plantillas de categoría marketing.
 */

use App\Livewire\WhatsAppChatCenter;
use App\Models\ContactConsent;
use App\Models\Store;
use App\Models\StoreManager;
use App\Models\User;
use App\Models\WhatsAppTemplate;
use App\Services\Identity\ConsentService;
use App\Services\Workshop\CommercialMessageService;
use App\Services\Workshop\WorkOrderActor;
use App\Services\Workshop\WorkOrderService;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

const PROSPECT = '573001112233';

beforeEach(function () {
    Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.c.' . uniqid()]]])]);
    approvedReportTemplate();
    $this->invitation = WhatsAppTemplate::create([
        'name' => 'invitacion_registro', 'body_preview' => 'Regístrate', 'language' => 'es_CO', 'type' => 'marketing',
        'purpose' => WhatsAppTemplate::PURPOSE_COMMERCIAL_INVITATION, 'meta_status' => WhatsAppTemplate::META_APPROVED,
    ]);
    $this->store = Store::factory()->subscribed()->create();
    $this->mechanic = StoreManager::create(['store_id' => $this->store->id, 'phone' => '573101111111', 'name' => 'M']);
});

function sentTemplates(): array
{
    return Http::recorded()->map(fn ($p) => $p[0]->data()['template']['name'] ?? null)->filter()->values()->all();
}

it('enviar un informe no envía la invitación comercial ni la habilita', function () {
    $actor = WorkOrderActor::whatsapp($this->mechanic);
    $order = app(WorkOrderService::class)->register($actor, [
        'plate' => 'ABC123', 'services' => [['description' => 'Aceite']], 'customer_phone' => PROSPECT,
    ], \App\Services\Workshop\ReportAuthorizationEvidence::whatsappButton('wamid.btn', 'test'))->order;
    $order = finalizeOrder($order);
    app(\App\Services\Workshop\WorkOrderReportService::class)->request($order, $actor);

    expect(sentTemplates())->toBe(['informe_orden'])
        ->and(app(CommercialMessageService::class)->sendInvitation(PROSPECT))->toBe(CommercialMessageService::NO_CONSENT)
        ->and(sentTemplates())->toBe(['informe_orden']);
});

it('con autorización comercial vigente se envía la invitación de la plataforma', function () {
    app(ConsentService::class)->grant(PROSPECT, ContactConsent::PURPOSE_COMMERCIAL, ContactConsent::SOURCE_WHATSAPP, 'wamid.optin');

    expect(app(CommercialMessageService::class)->sendInvitation(PROSPECT))->toBe(CommercialMessageService::SENT)
        ->and(sentTemplates())->toBe(['invitacion_registro']);
});

it('una autorización comercial revocada bloquea la invitación', function () {
    $consents = app(ConsentService::class);
    $consents->grant(PROSPECT, ContactConsent::PURPOSE_COMMERCIAL, ContactConsent::SOURCE_WHATSAPP);
    $consents->revoke(PROSPECT, ContactConsent::PURPOSE_COMMERCIAL, ContactConsent::SOURCE_WHATSAPP);

    expect(app(CommercialMessageService::class)->sendInvitation(PROSPECT))->toBe(CommercialMessageService::NO_CONSENT);
    Http::assertNothingSent();
});

it('sin plantilla comercial aprobada no envía', function () {
    $this->invitation->update(['meta_status' => WhatsAppTemplate::META_PAUSED]);
    app(ConsentService::class)->grant(PROSPECT, ContactConsent::PURPOSE_COMMERCIAL, ContactConsent::SOURCE_WHATSAPP);

    expect(app(CommercialMessageService::class)->sendInvitation(PROSPECT))->toBe(CommercialMessageService::TEMPLATE_UNAVAILABLE);
});

it('la categoría de la plantilla debe corresponder a su uso (operativa vs comercial)', function () {
    expect(fn () => WhatsAppTemplate::create(['name' => 'x', 'body_preview' => 'x', 'language' => 'es_CO', 'type' => 'marketing', 'purpose' => WhatsAppTemplate::PURPOSE_WORK_ORDER_REPORT]))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => WhatsAppTemplate::create(['name' => 'y', 'body_preview' => 'y', 'language' => 'es_CO', 'type' => 'utility', 'purpose' => WhatsAppTemplate::PURPOSE_COMMERCIAL_INVITATION]))
        ->toThrow(InvalidArgumentException::class);
});

it('desde el chat del panel, una plantilla de marketing exige autorización comercial del contacto', function () {
    $this->actingAs(User::factory()->create(['store_id' => $this->store->id]));

    Livewire::test(WhatsAppChatCenter::class)->call('sendTemplate', $this->invitation->id, [], PROSPECT);
    expect(sentTemplates())->toBe([]);

    app(ConsentService::class)->grant(PROSPECT, ContactConsent::PURPOSE_COMMERCIAL, ContactConsent::SOURCE_PANEL);
    Livewire::test(WhatsAppChatCenter::class)->call('sendTemplate', $this->invitation->id, [], PROSPECT);
    expect(sentTemplates())->toBe(['invitacion_registro']);
});
