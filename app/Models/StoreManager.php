<?php

namespace App\Models;

use App\Support\Phone;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Pertenencia de un teléfono a un taller (personal: mecánico o encargado).
 * Un mismo teléfono puede pertenecer a varios talleres (único por
 * store_id + phone). Es la fuente de verdad del rol de taller; la identidad
 * de la persona es el Contact con el mismo teléfono.
 */
#[Fillable(['store_id', 'name', 'phone', 'is_active'])]
class StoreManager extends Model
{
    protected $table = 'store_managers';

    protected $attributes = [
        'is_active' => true,
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            // Heredado: la ventana de 24 h ahora es por teléfono (WhatsAppSession).
            'last_inbound_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (StoreManager $manager) {
            $manager->phone = Phone::normalizeOrFail($manager->phone);

            if (Phone::platform() !== '' && $manager->phone === Phone::platform()) {
                throw new \InvalidArgumentException('El número del encargado no puede ser el número central de WhatsApp.');
            }
        });

        // Toda pertenencia tiene su identidad por teléfono.
        static::saved(fn (StoreManager $manager) => Contact::createOrFirst(['phone' => $manager->phone]));
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'phone', 'phone');
    }

    /** Dentro de la ventana de 24 h del número central → texto libre permitido. */
    public function canReceiveFreeText(): bool
    {
        return WhatsAppSession::canReceiveFreeText($this->phone);
    }

    /** Solo dígitos (formato de WhatsApp: código de país + número). */
    public static function normalizePhone(?string $phone): string
    {
        return Phone::normalize($phone);
    }
}
