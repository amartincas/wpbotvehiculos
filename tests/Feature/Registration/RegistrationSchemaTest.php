<?php

use App\Models\Contact;
use App\Models\Store;
use App\Models\StoreAuditEvent;
use App\Models\WhatsAppSession;
use App\Models\WhatsAppTemplate;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

describe('M6: campos de registro en stores', function () {
    it('agrega ciudad, contacto solicitante y referencia de registro', function () {
        expect(Schema::hasColumns('stores', ['city', 'registered_by_contact_id', 'registration_reference']))->toBeTrue();
    });

    it('los talleres existentes o creados sin registro quedan con NULL', function () {
        $store = Store::factory()->create();

        expect($store->fresh()->city)->toBeNull()
            ->and($store->fresh()->registered_by_contact_id)->toBeNull()
            ->and($store->fresh()->registration_reference)->toBeNull()
            ->and($store->registeredBy)->toBeNull();
    });

    it('registration_reference es única y admite varios NULL', function () {
        Store::factory()->count(2)->create();
        $first = Store::factory()->create();
        $first->forceFill(['registration_reference' => 'wsr:abc'])->save();

        $second = Store::factory()->create();

        expect(fn () => $second->forceFill(['registration_reference' => 'wsr:abc'])->save())
            ->toThrow(QueryException::class);
        expect(Store::whereNull('registration_reference')->count())->toBe(3);
    });

    it('relaciona el taller con el contacto solicitante y lo desvincula si el contacto se borra', function () {
        $contact = Contact::create(['phone' => '573001234567', 'name' => 'Ana']);
        $store = Store::factory()->create(['status' => Store::STATUS_PENDING]);
        $store->forceFill(['registered_by_contact_id' => $contact->id, 'city' => 'Cali'])->save();

        expect($store->fresh()->registeredBy->is($contact))->toBeTrue()
            ->and($store->fresh()->city)->toBe('Cali');

        $contact->delete();
        expect($store->fresh()->registered_by_contact_id)->toBeNull();
    });

    it('la ciudad es asignable; la referencia y el solicitante no', function () {
        $store = new Store(['name' => 'X', 'city' => 'Pasto', 'registration_reference' => 'wsr:x', 'registered_by_contact_id' => 1]);

        expect($store->city)->toBe('Pasto')
            ->and($store->registration_reference)->toBeNull()
            ->and($store->registered_by_contact_id)->toBeNull();
    });

    it('cambiar ciudad o datos de registro no requiere AuditedWrite (no son campos protegidos)', function () {
        $store = Store::factory()->create();

        $store->update(['city' => 'Medellín']);
        expect($store->fresh()->city)->toBe('Medellín');
    });
});

describe('M7: borrador de registro en la sesión', function () {
    it('guarda y recupera el borrador como arreglo', function () {
        $session = WhatsAppSession::forPhone('573001234567');
        $draft = [
            'nonce' => 'n1',
            'version' => 1,
            'status' => 'awaiting',
            'data' => ['workshop_name' => 'Taller Sur', 'city' => 'Cali', 'person_name' => 'Ana'],
            'expires_at' => now()->addMinutes(30)->toIso8601String(),
        ];

        $session->forceFill(['registration_draft' => $draft])->save();

        expect(WhatsAppSession::forPhone('573001234567')->registration_draft)->toBe($draft);
    });

    it('sin borrador es NULL y no afecta el resto de la sesión', function () {
        WhatsAppSession::touchInbound('573001234567');
        $session = WhatsAppSession::forPhone('573001234567');

        expect($session->registration_draft)->toBeNull()
            ->and(WhatsAppSession::canReceiveFreeText('573001234567'))->toBeTrue();
    });
});

describe('constantes', function () {
    it('el aviso de registro aprobado es un uso operativo (utility) con etiqueta', function () {
        expect(WhatsAppTemplate::PURPOSES[WhatsAppTemplate::PURPOSE_REGISTRATION_APPROVED])->toBe('utility')
            ->and(WhatsAppTemplate::PURPOSE_LABELS)->toHaveKey(WhatsAppTemplate::PURPOSE_REGISTRATION_APPROVED);
    });

    it('una plantilla de registro aprobado debe ser utility y se encuentra por su uso', function () {
        expect(fn () => WhatsAppTemplate::create(['name' => 'registro_mkt', 'body_preview' => 'x', 'language' => 'es_CO', 'type' => 'marketing', 'purpose' => WhatsAppTemplate::PURPOSE_REGISTRATION_APPROVED]))
            ->toThrow(InvalidArgumentException::class);

        $template = WhatsAppTemplate::create(['name' => 'registro_aprobado', 'body_preview' => 'Tu registro fue aprobado', 'language' => 'es_CO', 'type' => 'utility', 'purpose' => WhatsAppTemplate::PURPOSE_REGISTRATION_APPROVED, 'meta_status' => WhatsAppTemplate::META_APPROVED]);

        expect(WhatsAppTemplate::approvedFor(WhatsAppTemplate::PURPOSE_REGISTRATION_APPROVED)?->is($template))->toBeTrue();
    });

    it('existe el origen de auditoría del registro por WhatsApp y cabe en la columna', function () {
        expect(strlen(StoreAuditEvent::SOURCE_WHATSAPP_REGISTRATION))->toBeLessThanOrEqual(30)
            ->and(strlen(WhatsAppTemplate::PURPOSE_REGISTRATION_APPROVED))->toBeLessThanOrEqual(40);
    });
});
