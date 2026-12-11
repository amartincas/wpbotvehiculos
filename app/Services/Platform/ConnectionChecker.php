<?php

namespace App\Services\Platform;

use App\Services\AI\Providers\AIProviderFactory;
use App\Services\WhatsAppService;

/**
 * Prueba la configuración ACTIVA (panel o .env) contra el servicio externo y
 * registra el resultado con su huella, de modo que "conectado" solo se
 * muestra mientras las credenciales probadas sigan siendo las activas.
 *
 * La prueba es independiente del guardado: guardar no exige que el servicio
 * esté disponible.
 */
final class ConnectionChecker
{
    public static function whatsapp(): CheckResult
    {
        $credentials = PlatformSettings::whatsapp();
        $result = WhatsAppService::checkCredentials($credentials);

        if ($credentials->isComplete()) {
            PlatformSettings::recordWhatsAppCheck($credentials, $result);
        }

        return $result;
    }

    public static function ai(): CheckResult
    {
        $primary = PlatformSettings::aiPrimary();

        if (!$primary) {
            return new CheckResult(CheckResult::CONFIG, 'No hay proveedor de IA habilitado y completo (ni en el panel ni en el .env).');
        }

        $result = AIProviderFactory::fromEndpoint($primary)->checkModel();
        PlatformSettings::recordAiCheck($primary, $result);

        return $result;
    }
}
