<?php

namespace App\Services\Billing;

use App\Services\Admin\AdminActionException;

/**
 * Posible pago duplicado sin referencia (mismo taller, monto y fecha). Se
 * puede continuar confirmándolo explícitamente; la confirmación queda en el
 * evento payment_recorded.
 */
class DuplicatePaymentWarning extends AdminActionException
{
}
