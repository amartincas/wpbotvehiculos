<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Vehículo GLOBAL de la plataforma, identificado por placa normalizada. No
 * pertenece a ningún taller: cada orden conserva el taller que la registró.
 * Los datos descriptivos solo se completan (un taller no sobrescribe lo que
 * otro ya registró).
 */
#[Fillable(['plate', 'brand', 'model', 'year'])]
class Vehicle extends Model
{
    public const PLATE_PATTERN = '/^[A-Z0-9]{5,8}$/';

    protected static function booted(): void
    {
        static::saving(function (Vehicle $vehicle) {
            $vehicle->plate = self::normalizePlateOrFail($vehicle->plate);
        });
    }

    /** Mayúsculas, sin espacios ni guiones: "abc-123" → "ABC123". */
    public static function normalizePlate(?string $plate): string
    {
        return strtoupper(preg_replace('/[^A-Za-z0-9]+/', '', (string) $plate));
    }

    public static function isValidPlate(?string $plate): bool
    {
        return (bool) preg_match(self::PLATE_PATTERN, self::normalizePlate($plate));
    }

    /** @throws \InvalidArgumentException */
    public static function normalizePlateOrFail(?string $plate): string
    {
        if (!self::isValidPlate($plate)) {
            throw new \InvalidArgumentException('Placa inválida: se esperan entre 5 y 8 letras o números.');
        }

        return self::normalizePlate($plate);
    }

    public function workOrders(): HasMany
    {
        return $this->hasMany(WorkOrder::class);
    }

    public function owners(): HasMany
    {
        return $this->hasMany(VehicleOwner::class);
    }

    public function description(): string
    {
        return trim(implode(' ', array_filter([$this->brand, $this->model, $this->year])));
    }
}
