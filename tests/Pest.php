<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

/*
| Fixtures de webhooks de Meta (WhatsApp Cloud API). No requieren un número
| real: reproducen la estructura entry[] → changes[] → value que envía Meta.
*/

const TEST_META_APP_SECRET = 'test-app-secret';
const TEST_META_VERIFY_TOKEN = 'test-verify-token';

const TEST_CENTRAL_PNID = \Tests\TestCase::CENTRAL_PHONE_NUMBER_ID;

/** Un `change` de Meta para el número $phoneNumberId (por defecto, el central). */
function metaChange(string $phoneNumberId = TEST_CENTRAL_PNID, array $messages = [], array $statuses = []): array
{
    $value = [
        'messaging_product' => 'whatsapp',
        'metadata' => [
            'display_phone_number' => '15550000000',
            'phone_number_id' => $phoneNumberId,
        ],
    ];

    if ($messages) {
        $value['contacts'] = [['profile' => ['name' => 'Cliente'], 'wa_id' => $messages[0]['from'] ?? null]];
        $value['messages'] = $messages;
    }

    if ($statuses) {
        $value['statuses'] = $statuses;
    }

    return ['field' => 'messages', 'value' => $value];
}

/** Mensaje de texto entrante. */
function metaTextMessage(string $from, string $body, ?string $wamid = null): array
{
    return [
        'from' => $from,
        'id' => $wamid ?? 'wamid.' . \Illuminate\Support\Str::random(24),
        'timestamp' => (string) now()->timestamp,
        'type' => 'text',
        'text' => ['body' => $body],
    ];
}

/** Respuesta a un botón/lista interactivo (p. ej. selección de contexto). */
function metaInteractiveReply(string $from, string $replyId, string $title = 'opción', string $kind = 'button_reply', ?string $wamid = null): array
{
    return [
        'from' => $from,
        'id' => $wamid ?? 'wamid.' . \Illuminate\Support\Str::random(24),
        'timestamp' => (string) now()->timestamp,
        'type' => 'interactive',
        'interactive' => ['type' => $kind, $kind => ['id' => $replyId, 'title' => $title]],
    ];
}

/** Payload completo con uno o varios changes (cada uno en su entry). */
function metaPayload(array ...$changes): array
{
    return [
        'object' => 'whatsapp_business_account',
        'entry' => array_map(fn (array $change) => [
            'id' => 'WABA_ID',
            'changes' => [$change],
        ], $changes),
    ];
}

/** Firma el cuerpo como lo haría Meta (X-Hub-Signature-256). */
function metaSignature(string $body, string $secret = TEST_META_APP_SECRET): string
{
    return 'sha256=' . hash_hmac('sha256', $body, $secret);
}

/** POST firmado al webhook. */
function postMetaWebhook(array $payload, ?string $signature = null): \Illuminate\Testing\TestResponse
{
    $body = json_encode($payload);

    return test()->call(
        'POST',
        '/api/whatsapp/webhook',
        [],
        [],
        [],
        [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => $signature ?? metaSignature($body),
        ],
        $body
    );
}

/**
 * Fecha de hoy en la hora local del taller, la misma que usa
 * WorkOrderService para el valor por defecto y el límite de service_date.
 * Con now() en UTC, entre las 19:00 y la medianoche de Bogotá la fecha sería
 * la de mañana y la orden se rechazaría como fecha futura.
 */
function storeToday(?\App\Models\Store $store = null): \Carbon\CarbonInterface
{
    return now()->setTimezone($store?->localTimezone() ?? \App\Models\Store::DEFAULT_TIMEZONE);
}

/**
 * Finaliza una orden abierta mediante el servicio (acción explícita): por
 * defecto, el gestor que la abrió o el usuario del panel que la creó. El
 * informe solo se envía con la orden finalizada.
 */
function finalizeOrder(\App\Models\WorkOrder $order, ?\App\Services\Workshop\WorkOrderActor $actor = null): \App\Models\WorkOrder
{
    $order = $order->fresh(['createdByManager.store', 'store']);
    $actor ??= $order->createdByManager
        ? \App\Services\Workshop\WorkOrderActor::whatsapp($order->createdByManager)
        : \App\Services\Workshop\WorkOrderActor::panel($order->store, \App\Models\User::findOrFail($order->created_by_user_id));

    return app(\App\Services\Workshop\WorkOrderService::class)->finalize($order, $actor)->order;
}

/** Plantilla de informe de orden aprobada (plataforma). */
function approvedReportTemplate(): \App\Models\WhatsAppTemplate
{
    return \App\Models\WhatsAppTemplate::create([
        'name' => 'informe_orden',
        'body_preview' => \App\Services\Workshop\WorkOrderReportFormatter::TEMPLATE_BODY,
        'language' => 'es_CO',
        'type' => 'utility',
        'purpose' => \App\Models\WhatsAppTemplate::PURPOSE_WORK_ORDER_REPORT,
        'meta_status' => \App\Models\WhatsAppTemplate::META_APPROVED,
        'parameters_map' => \App\Services\Workshop\WorkOrderReportFormatter::TEMPLATE_MAP,
    ]);
}
