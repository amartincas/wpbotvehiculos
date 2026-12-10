#!/bin/bash
# Atiende la cola desde cron en hosting compartido (sin Supervisor ni
# procesos permanentes). Ejecutar CADA MINUTO:
#
#   * * * * * /bin/bash /home/<usuario>/<ruta>/wpbotvehiculos/deploy/queue-worker.sh >/dev/null 2>&1
#
# - flock -n: si la ejecución anterior sigue trabajando, esta sale sin hacer
#   nada (nunca hay dos workers a la vez).
# - --stop-when-empty: termina cuando no quedan jobs disponibles.
# - --max-time=50: no toma jobs nuevos pasados 50 s (el que esté en curso
#   termina; flock evita el solapamiento).
# - --timeout=240 (< DB_QUEUE_RETRY_AFTER=300): corta un job colgado. Requiere
#   la extensión pcntl en PHP CLI; sin ella, el corte no se aplica.
# - --tries=1: ProcessWhatsAppMessage se rige por su retryUntil();
#   SendWorkOrderReport hace un solo intento (el reintento lo pide el taller).
set -u

APP_DIR="$(cd "$(dirname "$0")/.." && pwd)"
# Binario de PHP 8.4 del servidor (verificar con: ls /opt/alt/php84/usr/bin/php).
PHP_BIN="${PHP_BIN:-/opt/alt/php84/usr/bin/php}"
LOCK_FILE="${APP_DIR}/storage/framework/queue-worker.lock"
LOG_FILE="${APP_DIR}/storage/logs/queue-worker.log"

if [ ! -x "$PHP_BIN" ]; then
    echo "$(date -u +%FT%TZ) ERROR: no existe $PHP_BIN" >> "$LOG_FILE"
    exit 1
fi

cd "$APP_DIR" || exit 1

flock -n "$LOCK_FILE" "$PHP_BIN" artisan queue:work database \
    --queue=default \
    --stop-when-empty \
    --max-time=50 \
    --timeout=240 \
    --tries=1 \
    --sleep=1 \
    >> "$LOG_FILE" 2>&1
