<?php

use App\Models\Store;
use App\Models\SubscriptionPayment;
use App\Models\User;
use App\Services\Billing\SubscriptionService;

/*
| Ayudas de las pruebas de talleres, pagos y suscripciones.
*/

function billingAdmin(): User
{
    return User::factory()->create(['is_super_admin' => true]);
}

/** Taller con estado y revisión dados (el factory crea sin pasar por las guardas de actualización). */
function billingStore(string $status = Store::STATUS_PENDING, ?string $review = Store::REVIEW_APPROVED): Store
{
    return Store::factory()->create(['status' => $status, 'review_decision' => $review]);
}

function recordPayment(Store $store, User $admin, array $overrides = [], bool $confirmDuplicate = false): SubscriptionPayment
{
    return app(SubscriptionService::class)->recordPayment($store, [
        'plan_code' => 'plan_30d',
        'amount' => '150000',
        'method' => 'transferencia',
        'reference' => 'TRX-' . fake()->unique()->numerify('######'),
        'received_at' => now('America/Bogota')->toDateString(),
        ...$overrides,
    ], $admin, $confirmDuplicate);
}

function validatedPayment(Store $store, User $admin, array $overrides = []): SubscriptionPayment
{
    return app(SubscriptionService::class)->validatePayment(recordPayment($store, $admin, $overrides), $admin, 'Comprobante bancario revisado');
}

function enforcePaymentRule(bool $on = true): void
{
    config(['subscriptions.enforce_payment_rule' => $on]);
}
