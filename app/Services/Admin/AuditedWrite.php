<?php

namespace App\Services\Admin;

use Closure;

/**
 * Autorización temporal para escribir campos administrativos protegidos
 * (estado del taller, suscripciones, pagos). Solo la abren los servicios
 * auditados; las guardas de los modelos la exigen.
 *
 * La autorización se libera SIEMPRE en finally, también ante excepciones
 * (el worker de cola es un proceso de larga duración). Admite anidamiento.
 */
final class AuditedWrite
{
    public const STORE = 'store';
    public const SUBSCRIPTION = 'subscription';
    public const PAYMENT = 'payment';

    /** @var list<list<string>> */
    private static array $stack = [];

    /**
     * @template T
     * @param  string|list<string>  $scopes
     * @param  Closure(): T  $fn
     * @return T
     */
    public static function run(string|array $scopes, Closure $fn): mixed
    {
        self::$stack[] = (array) $scopes;

        try {
            return $fn();
        } finally {
            array_pop(self::$stack);
        }
    }

    public static function allows(string $scope): bool
    {
        foreach (self::$stack as $scopes) {
            if (in_array($scope, $scopes, true)) {
                return true;
            }
        }

        return false;
    }
}
