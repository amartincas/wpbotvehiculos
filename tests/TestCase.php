<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /** Número central de pruebas (WhatsApp de la plataforma). */
    public const CENTRAL_PHONE_NUMBER_ID = 'pnid_central';
    public const CENTRAL_ACCESS_TOKEN = 'token-central';
    public const CENTRAL_DISPLAY_PHONE = '573000000000';

    protected function setUp(): void
    {
        parent::setUp();

        // Los tests no dependen de assets compilados.
        $this->withoutVite();

        // La fila de plataforma se memoiza en un estático: sin esto, la de
        // un test anterior (ya revertida en BD) se filtraría al siguiente.
        \App\Models\WhatsAppPlatformSetting::flushCache();

        config([
            'services.whatsapp.phone_number_id' => self::CENTRAL_PHONE_NUMBER_ID,
            'services.whatsapp.access_token' => self::CENTRAL_ACCESS_TOKEN,
            'services.whatsapp.display_phone' => self::CENTRAL_DISPLAY_PHONE,
            'services.whatsapp.business_account_id' => 'waba_central',
        ]);
    }
}
