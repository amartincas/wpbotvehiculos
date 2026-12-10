<?php

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

/**
 * Aislamiento por restaurante para modelos con columna `store_id`.
 *
 * Solo actúa cuando hay un usuario autenticado del panel que NO es
 * superadmin: limita las consultas a su store y fuerza su store_id al crear
 * o actualizar (un formulario manipulado no puede escribir en otro store).
 *
 * Sin usuario autenticado (webhook, jobs, consola) no aplica ningún filtro:
 * esos procesos trabajan siempre con un store_id explícito.
 */
trait BelongsToStore
{
    public static function bootBelongsToStore(): void
    {
        static::addGlobalScope('store', function (Builder $builder) {
            $user = static::storeScopeUser();

            if (!$user) {
                return;
            }

            $column = $builder->getModel()->qualifyColumn('store_id');

            if ($user->store_id) {
                $builder->where($column, $user->store_id);
            } else {
                // Usuario sin store y sin superadmin: no ve nada.
                $builder->whereRaw('1 = 0');
            }
        });

        $enforce = function ($model) {
            $user = static::storeScopeUser();

            if ($user && $user->store_id) {
                $model->store_id = $user->store_id;
            }
        };

        static::creating($enforce);
        static::updating($enforce);
    }

    /**
     * Usuario del panel al que se aplica el aislamiento, o null si no aplica
     * (sin sesión o superadmin).
     */
    protected static function storeScopeUser(): ?\App\Models\User
    {
        $user = Auth::guard('web')->user();

        if (!$user instanceof \App\Models\User || $user->is_super_admin) {
            return null;
        }

        return $user;
    }
}
