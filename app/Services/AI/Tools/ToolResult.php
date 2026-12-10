<?php

namespace App\Services\AI\Tools;

use App\Services\Workshop\WorkOrderException;

final class ToolResult
{
    public static function ok(mixed $data): array
    {
        return ['ok' => true, 'data' => $data];
    }

    public static function error(string $code, string $message, array $details = []): array
    {
        return ['ok' => false, 'error' => array_filter(['code' => $code, 'message' => $message, 'details' => $details])];
    }

    public static function fromException(WorkOrderException $e): array
    {
        return self::error($e->errorCode, $e->getMessage(), $e->errors);
    }

    /** @return array|null argumentos decodificados, o null si el JSON es inválido */
    public static function decode(string $json): ?array
    {
        $decoded = json_decode($json ?: '{}', true);

        return is_array($decoded) ? $decoded : null;
    }

    public static function fn(string $name, string $description, array $parameters): array
    {
        return ['type' => 'function', 'function' => ['name' => $name, 'description' => $description, 'parameters' => $parameters]];
    }
}
