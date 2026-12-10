<?php

namespace App\Filament\Pages\Auth;

use App\Models\Store;
use App\Models\User;
use Filament\Auth\Pages\Register;
use Filament\Auth\Http\Responses\Contracts\RegistrationResponse;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rules\Password;

class CustomRegister extends Register
{
    /**
     * Filament inicia sesión tras registrar. Como el restaurante nace
     * inactivo, el usuario aún no puede entrar al panel: se cierra la sesión
     * y se le informa que su cuenta está pendiente de activación, en lugar
     * de dejarlo en un 403.
     */
    public function register(): ?RegistrationResponse
    {
        $response = parent::register();

        $user = Filament::auth()->user();

        if ($response && $user instanceof User && !$user->canAccessPanel(Filament::getCurrentOrDefaultPanel())) {
            Filament::auth()->logout();

            Notification::make()
                ->title('Cuenta creada')
                ->body('Tu restaurante quedó pendiente de activación. Te avisaremos cuando esté listo para operar.')
                ->success()
                ->send();

            $this->redirect(Filament::getLoginUrl());

            return null;
        }

        return $response;
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                $this->getNameFormComponent(),
                $this->getEmailFormComponent(),
                $this->getStoreNameFormComponent(),
                $this->getPasswordFormComponent(),
                $this->getPasswordConfirmationFormComponent(),
            ]);
    }

    protected function getStoreNameFormComponent(): Component
    {
        return TextInput::make('store_name')
            ->label(__('Nombre de la Tienda'))
            ->hint(__('The name of your WhatsApp Bot Store'))
            ->required()
            ->maxLength(255);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRegistration(array $data): Model
    {
        return $this->wrapInDatabaseTransaction(function () use ($data) {
            // 1. Create the Store with defaults
            // Nace INACTIVO: el superadmin lo activa y conecta su WhatsApp
            // (onboarding manual de Meta) antes de que pueda operar.
            $store = Store::create([
                'name' => $data['store_name'],
                'status' => 'inactive',
                'personality_type' => 'asesor',
                'system_prompt' => 'You are a helpful assistant.',
            ]);

            // 2. Remove store_name from user data and add store_id
            unset($data['store_name']);
            $data['store_id'] = $store->id;
            $data['is_super_admin'] = false;

            // 3. Create the User and assign to the store
            return User::create($data);
        });
    }
}

