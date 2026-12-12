<?php

namespace App\Services\Admin;

use RuntimeException;

/**
 * Una operación administrativa no cumple las reglas de negocio. El mensaje
 * es apto para mostrarlo al superadmin (panel o comando por WhatsApp).
 */
class AdminActionException extends RuntimeException
{
}
