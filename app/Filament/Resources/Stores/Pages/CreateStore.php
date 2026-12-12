<?php

namespace App\Filament\Resources\Stores\Pages;

use App\Filament\Resources\Stores\StoreResource;
use App\Models\User;
use App\Services\Admin\StoreAdminService;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/**
 * Alta por el superadmin: el taller nace pendiente con el registro aprobado
 * (auditado) y no opera hasta activar una suscripción pagada o conceder demo.
 */
class CreateStore extends CreateRecord
{
    protected static string $resource = StoreResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        /** @var User $user */
        $user = Auth::user();

        return app(StoreAdminService::class)->createByAdmin($data, $user);
    }
}
