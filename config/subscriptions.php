<?php

/*
| Suscripciones de talleres (pago manual, sin pasarela).
|
| - Almacenamiento en UTC; cálculos comerciales en la zona de facturación.
| - El plan elegido se COPIA en el pago (duración y unidad): cambiar este
|   archivo después no altera pagos ni periodos ya registrados.
| - duration_unit: 'day' (días calendario) o 'month' (meses calendario, sin
|   desbordar: 31-ene + 1 mes = 28/29-feb). El vencimiento es exclusivo.
| - Sin precios: el administrador registra el monto efectivamente pagado.
*/

return [

    'billing_timezone' => 'America/Bogota',

    // Regla nueva de operación (demo opera; active exige suscripción vigente
    // con pago validado). Apagada hasta regularizar los talleres existentes.
    'enforce_payment_rule' => (bool) env('SUBSCRIPTIONS_ENFORCE_PAYMENT_RULE', false),

    'default_currency' => 'COP',

    'payment_methods' => [
        'transferencia' => 'Transferencia',
        'consignacion' => 'Consignación',
        'efectivo' => 'Efectivo',
        'otro' => 'Otro',
    ],

    // Métodos que exigen referencia bancaria.
    'methods_requiring_reference' => ['transferencia', 'consignacion'],

    'plans' => [
        'plan_30d' => [
            'label' => '30 días',
            'duration_value' => 30,
            'duration_unit' => 'day',
            'enabled' => true,
        ],
        // Futuros (deshabilitados hasta que se aprueben):
        // 'plan_3m' => ['label' => '3 meses', 'duration_value' => 3, 'duration_unit' => 'month', 'enabled' => false],
    ],

];
