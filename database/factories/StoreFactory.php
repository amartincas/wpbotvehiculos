<?php

namespace Database\Factories;

use App\Models\Store;
use App\Models\StoreSubscription;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Store>
 *
 * Las columnas stores.wa_* son heredadas (el WhatsApp es el número central
 * de la plataforma): el factory no las llena.
 */
class StoreFactory extends Factory
{
    protected $model = Store::class;

    public function definition(): array
    {
        return [
            'name' => fake()->company(),
            'status' => 'active',
            'personality_type' => 'asesor',
            'system_prompt' => 'Eres el asistente del taller.',
        ];
    }

    public function inactive(): static
    {
        return $this->state(fn () => ['status' => 'inactive']);
    }

    /** Con una suscripción vigente (desde ayer, por $days días más). */
    public function subscribed(int $days = 30): static
    {
        return $this->afterCreating(fn (Store $store) => StoreSubscription::create([
            'store_id' => $store->id,
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addDays($days),
            'status' => StoreSubscription::STATUS_ACTIVE,
        ]));
    }
}
