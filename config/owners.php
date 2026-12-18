<?php

/*
 * Módulo del propietario (WhatsApp).
 *
 * access_mode:
 *   open          cualquier propietario REGISTRADO usa las funciones, sin pago.
 *   subscription  exige una suscripción activa según OwnerEntitlements
 *                 (mientras no existan planes, nadie la tiene: acceso denegado).
 */
return [
    'access_mode' => env('OWNER_ACCESS_MODE', 'open'),

    // Vigencia de una vista previa con botones (confirmar / cancelar).
    'draft_ttl_minutes' => (int) env('OWNER_DRAFT_TTL_MINUTES', 30),

    // Zona horaria de los propietarios (no pertenecen a un taller).
    'timezone' => env('OWNER_TIMEZONE', 'America/Bogota'),

    // Hora local a la que se envía un recordatorio el día de su fecha.
    'reminder_hour' => (int) env('OWNER_REMINDER_HOUR', 9),

    // Retraso máximo de un recordatorio por fecha respecto a su hora prevista
    // (p. ej. worker detenido). Pasado ese margen NO se envía tarde: queda
    // «Vencido sin enviar». 12 h: el aviso de las 9:00 aún llega el mismo día.
    'reminder_max_delay_hours' => (int) env('OWNER_REMINDER_MAX_DELAY_HOURS', 12),
];
