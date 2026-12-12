<?php

namespace App\Services\Admin;

use LogicException;

/** Escritura directa de un campo protegido fuera de los servicios auditados. */
class ProtectedWriteException extends LogicException
{
}
