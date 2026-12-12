# Despliegue por Git — entorno de pruebas (staging) en hosting compartido

Objetivo: un entorno **independiente** para la validación E2E supervisada. Tiene
su propio subdominio, su propia base de datos, su propio número de WhatsApp de
pruebas y sus propias credenciales. No reutiliza nada de otros proyectos
alojados en la misma cuenta.

El código llega al servidor **solo por Git** (repositorio
`https://github.com/amartincas/wpbotvehiculos`, rama `main`). Cada despliegue
fija un **commit concreto**; revertir es volver al commit anterior. No se suben
archivos de aplicación por SFTP.

Cada paso trae una **verificación** y unas **condiciones de parada**. Si una
verificación falla, no se continúa: se anota el resultado y se corrige antes de
seguir.

Convenciones usadas en este documento:

- `PHP84`: binario PHP 8.4 del servidor. En CloudLinux suele ser
  `/opt/alt/php84/usr/bin/php`.
- `APP`: carpeta del proyecto (el clon de Git) en el servidor, por ejemplo
  `/home/<usuario>/wpbotvehiculos`. Debe estar **fuera** de `public_html`.
- `REPO`: URL de clonado. Repositorio público:
  `https://github.com/amartincas/wpbotvehiculos.git`. Privado: ver 0.13.
- El panel Filament está en la **raíz** del subdominio (`/`, `/login`), no en
  `/admin`.

### Qué viene en Git y qué no

| Viene en el repositorio | Se crea/instala en el servidor (no está en Git) |
|---|---|
| Código (`app/`, `config/`, `routes/`, `resources/`, `database/`, `deploy/`…) | `.env` (secretos del servidor) |
| `public/` completo, **incluido `public/build/`** (assets compilados) | `vendor/` (`composer install --no-dev`) |
| `composer.lock` | `storage/` con datos y logs (solo la estructura viene en Git) |
| Estructura de `storage/` y `bootstrap/cache/` (`.gitignore`) | `bootstrap/cache/*.php` (cachés de `artisan`) |

**`public/build` se versiona** porque el hosting no tiene Node.js: el build se
genera en la máquina de desarrollo y se publica en el mismo commit que el
código que lo usa (ver 1.2). En el servidor **nunca** se ejecuta `npm`.

---

## 0. Requisitos previos (verificar ANTES de desplegar)

| # | Requisito | Cómo verificar | Parar si… |
|---|-----------|----------------|-----------|
| 0.1 | Acceso SSH a la cuenta | `ssh <usuario>@<host>` | No hay SSH. Sin SSH no hay Git, composer, migraciones ni cron fiable. |
| 0.2 | PHP **8.4** en CLI | `ls /opt/alt/php84/usr/bin/php && /opt/alt/php84/usr/bin/php -v` | No existe PHP 8.4. El lock exige ≥ 8.4 y `platform_check` lo bloquea. |
| 0.3 | Extensiones de PHP 8.4 (CLI y web) | `PHP84 -m` | Falta alguna obligatoria (ver la lista de abajo). |
| 0.4 | Composer ejecutable con PHP 8.4 | `PHP84 $(which composer) -V` | Composer no corre con 8.4. |
| 0.5 | MySQL ≥ 8.0 o MariaDB ≥ 10.6 | En phpMyAdmin: `SELECT VERSION();` | La versión es menor: la cola usa `SKIP LOCKED`. |
| 0.6 | Cron cada minuto permitido | Panel → Cron Jobs | Si el mínimo es 5 min no se para: usar la variante 11.2. |
| 0.7 | `flock` disponible | `which flock` | No existe. Habría que adaptar el script. |
| 0.8 | Salida HTTPS hacia `graph.facebook.com`, `api.openai.com` y `github.com` | `curl -sS -o /dev/null -w "%{http_code}\n" https://graph.facebook.com/`, `curl -sS -o /dev/null -w "%{http_code}\n" https://api.openai.com/v1/models` (401 sin clave es correcto) y `git ls-remote REPO HEAD` | Timeout o error de conexión: hay un firewall saliente. |
| 0.9 | Subdominio con SSL válido | Navegador → `https://<subdominio>` sin aviso de certificado | No hay SSL. Meta exige HTTPS válido para el webhook. |
| 0.10 | Margen de inodos | Panel → estadísticas, o `quota -s` | Quedan menos de unos 20.000 inodos libres. `vendor` sin paquetes dev ocupa unos 10–12 k archivos; `.git` añade unos cientos. |
| 0.11 | Credenciales de Meta **de pruebas** | App de Meta, número de pruebas, WABA, token permanente | No existen, o pertenecen a otro proyecto. |
| 0.12 | Clave de **OpenAI** exclusiva para este entorno | — | No existe. OpenAI es el único proveedor habilitado para el agente (principal y respaldo) y el único que transcribe audios. |
| 0.13 | Git en el servidor y acceso al repositorio | `git --version` y `git ls-remote REPO HEAD` | No hay Git, o el repositorio es privado y no hay acceso. Privado: crear una **deploy key de solo lectura** (`ssh-keygen -t ed25519 -f ~/.ssh/wpbotvehiculos_deploy -N ""`, añadir la pública en GitHub → Settings → Deploy keys, sin permiso de escritura) y usar `REPO=git@github.com:amartincas/wpbotvehiculos.git` con `GIT_SSH_COMMAND="ssh -i ~/.ssh/wpbotvehiculos_deploy -o IdentitiesOnly=yes"`. Nunca guardar un token personal de GitHub en el servidor. |

**Extensiones obligatorias:** ctype, curl, dom, fileinfo, filter, hash, iconv,
intl, json, libxml, mbstring, openssl, pcre, pdo_mysql, session, tokenizer,
xmlreader, zip.

**Extensiones recomendadas:** pcntl y posix. Con ellas funciona `--timeout` del
worker. Sin ellas, el worker sigue funcionando, pero un job colgado no se corta.

Comprobación rápida:

```bash
PHP84=/opt/alt/php84/usr/bin/php
for e in ctype curl dom fileinfo filter hash iconv intl json libxml mbstring openssl pcre pdo_mysql session tokenizer xmlreader zip pcntl posix; do
  $PHP84 -m | grep -qi "^$e$" && echo "OK  $e" || echo "FALTA $e"
done
```

La versión de PHP del **subdominio** (la que sirve la web) se configura aparte,
en el panel (Select PHP Version o MultiPHP). Debe ser también 8.4, con las
mismas extensiones.

---

## 1. Preparación local (máquina de desarrollo) — antes de cada despliegue

### 1.1 Pruebas

```bash
php artisan test               # debe terminar sin fallos
php artisan migrate:status     # localmente, todas en "Ran"
```

### 1.2 Build del frontend (se publica en Git)

```bash
npm ci && npm run build
git status --porcelain public/build
```

- Si `git status` lista cambios en `public/build`, se incluyen **en el mismo
  commit** que los cambios de `resources/` que los producen.
- Verificación: `public/build/manifest.json` existe y cada archivo que referencia
  existe en `public/build/assets/`.

### 1.3 Commit y push a `main`

Tras el push, anota el **commit a desplegar** (`git rev-parse HEAD`) y
comprueba que el árbol limpio construye lo mismo:

```bash
git status --porcelain          # vacío
npm run build && git status --porcelain public/build   # vacío: el build publicado coincide con el código
```

**Parar si** los tests fallan, el build no genera `manifest.json` o el build
recién generado difiere del publicado.

---

## 2. Subdominio y document root

1. En el panel, crea el subdominio, por ejemplo `vehiculos-pruebas.<dominio>`.
2. Apunta su **document root** a `APP/public`, nunca a `APP`.
   - Si el panel no permite un document root fuera de `public_html`, **parar**.
   - No se debe copiar `public/` a otra carpeta ni editar `index.php` sin una
     revisión previa.
3. Asigna PHP 8.4 al subdominio.
4. Emite o activa el certificado SSL (AutoSSL o Let's Encrypt).

**Verificación:** `https://<subdominio>/up` debe devolver 200. Esto solo
funciona después del paso 9; antes, el 500 es esperable. En ningún caso debe
mostrarse un listado de archivos ni el código PHP.

**Parar si** `https://<subdominio>/.env`, `https://<subdominio>/composer.json`
o `https://<subdominio>/.git/config` responden con contenido. Eso significa que
el document root está mal.

---

## 3. Base de datos independiente

1. En el panel, crea una base de datos **nueva** y un usuario **nuevo**, solo
   con privilegios sobre esa base.
2. Prohibido reutilizar bases de datos o usuarios de otras aplicaciones de la
   cuenta.
3. Collation: `utf8mb4_unicode_ci`.

**Verificación:** la base está vacía (0 tablas) y el usuario solo ve esa base.

**Parar si** la base ya contiene tablas. No borrar nada: hay que crear otra.

---

## 4. Obtener el código (primera instalación)

> Si el entorno **ya existe** instalado por SFTP, no sigas este paso: usa la
> sección 15 (conversión a Git).

```bash
COMMIT=<commit anotado en 1.3>
git clone --branch main REPO APP
cd APP
git checkout --detach "$COMMIT"
git log -1 --oneline
```

Se despliega siempre un commit concreto en modo *detached*: el servidor nunca
"sigue" la rama por su cuenta.

**Verificación:**

```bash
ls artisan composer.lock public/index.php public/build/manifest.json
git status --porcelain     # vacío
```

**Parar si** falta alguno de esos archivos (en particular
`public/build/manifest.json`: el commit no incluye el build).

---

## 5. `.env`

```bash
cd APP
cp deploy/env.staging.example .env
chmod 600 .env
```

Edita `.env` y completa los valores marcados con `<…>` (ver los comentarios del
propio archivo). Importante:

- `APP_ENV=staging` y `APP_DEBUG=false`.
- `APP_URL` debe ser la URL `https://` exacta del subdominio.
- `DB_*` deben apuntar a la base de datos del paso 3.
- `APP_KEY` se deja **vacía** por ahora (paso 7).
- IA: `AI_PRIMARY_NAME=openai` y `AI_PRIMARY_BASE_URL=https://api.openai.com/v1`
  (o sin definir). Un respaldo (`AI_FALLBACK_*`) solo se usa si también es
  OpenAI con ese mismo endpoint; cualquier otro queda deshabilitado.

`.env` está en `.gitignore`: Git nunca lo toca.

**Parar si** algún valor proviene de otro proyecto (token, número, clave, base
de datos).

---

## 6. Dependencias PHP (sin paquetes de desarrollo)

```bash
cd APP
PHP84 $(which composer) install --no-dev --optimize-autoloader --no-interaction
```

Composer ejecuta al final `package:discover` y `filament:upgrade` con el mismo
PHP con el que se invoca. Por eso es importante llamarlo con `PHP84`.

**Verificación:**

```bash
PHP84 artisan --version         # Laravel Framework 13.x
PHP84 artisan about --only=environment
git status --porcelain          # sigue vacío (composer no modifica archivos versionados)
```

**Parar si** aparece `Your Composer dependencies require a PHP version ">= 8.4.0"`
(se usó otro PHP), falta alguna extensión o `git status` muestra cambios.

---

## 7. `APP_KEY` (solo en la primera instalación)

```bash
grep -q '^APP_KEY=base64:' .env && echo "YA EXISTE — no regenerar" || PHP84 artisan key:generate --force
```

Solo se genera si está vacía. Regenerarla después invalida las sesiones y
cualquier dato cifrado: `SESSION_ENCRYPT` y los secretos guardados desde
**Configuración Plataforma** (access token de WhatsApp y API key de IA).

---

## 8. Migraciones (en la base de datos NUEVA)

```bash
PHP84 artisan migrate:status    # todas "Pending"
PHP84 artisan migrate --force
PHP84 artisan migrate:status    # todas "Ran"
```

- Prohibido usar `migrate:fresh`, `migrate:refresh` o `migrate:reset`.
- No se ejecuta `db:seed`: el `DatabaseSeeder` solo crea un usuario de fábrica
  para pruebas locales.

**Verificación:** en phpMyAdmin existen `jobs`, `failed_jobs`, `cache`,
`sessions`, `users`, `stores`, `work_orders`, `work_order_drafts`,
`whatsapp_platform_settings`, `platform_setting_audits` y las demás tablas,
todas con motor InnoDB.

**Parar si** alguna migración falla. Anota el error y no reintentes a ciegas.

---

## 9. Permisos, storage y cachés

```bash
cd APP
chmod -R u+rwX,go-rwx storage bootstrap/cache
chmod 600 .env
PHP84 artisan optimize:clear
PHP84 artisan config:cache
PHP84 artisan route:cache
PHP84 artisan view:cache
PHP84 artisan filament:optimize   # cachea componentes e íconos de Filament
```

No hace falta `storage:link`: la aplicación no publica archivos en el disco
`public`.

**Verificación:**

- `https://<subdominio>/up` responde 200.
- `https://<subdominio>/login` muestra el login con estilos (si falta CSS,
  revisar `public/build` y `public/css/filament`).
- `storage/logs/laravel-YYYY-MM-DD.log` no contiene errores.

**Parar si** la página muestra una traza de error (señal de que `APP_DEBUG` no
está en false) o devuelve 500.

> Cada vez que se edite `.env`, hay que volver a ejecutar `PHP84 artisan config:cache`.

---

## 10. Superadmin del panel interno

```bash
PHP84 artisan make:filament-user        # nombre, correo y contraseña de pruebas
PHP84 artisan tinker --execute="App\Models\User::where('email','<correo>')->update(['is_super_admin'=>true]);"
```

**Verificación:** inicia sesión en `https://<subdominio>/login` y abre
**Configuración Plataforma** y **Estado del Sistema**. La configuración activa
de WhatsApp e IA debe indicar su fuente (panel o `.env`). Pulsa **Probar
WhatsApp** y **Probar IA**: solo entonces el estado pasa a «✅ Conectado».

---

## 11. Cola por cron

Hay una sola cola (`QUEUE_CONNECTION=database`) y **un solo worker**: nunca
dejar activas las dos variantes a la vez.

### 11.1 Cron cada minuto (recomendado)

El script es un archivo versionado: **no se edita en el servidor** (bloquearía
los siguientes `git checkout`). Si PHP 8.4 no está en `/opt/alt/php84/usr/bin/php`,
se indica con la variable `PHP_BIN` en la propia línea de cron.

```bash
bash APP/deploy/queue-worker.sh; echo "exit=$?"; tail -n 5 APP/storage/logs/queue-worker.log
```

Añade esta entrada en el panel (Cron Jobs):

```
* * * * * PHP_BIN=/opt/alt/php84/usr/bin/php /bin/bash APP/deploy/queue-worker.sh >/dev/null 2>&1
```

No hace falta `schedule:run`: el proyecto no define tareas programadas.

En modo mantenimiento (`artisan down`) el worker **no toma jobs**: los mensajes
esperan en la cola hasta `artisan up`.

**Verificación:** después de 2–3 minutos, `storage/logs/queue-worker.log` no
muestra errores y la tabla `jobs` sigue vacía.

Para comprobar que no hay solapamiento, ejecuta el script dos veces seguidas.
La segunda debe salir enseguida porque `flock` está ocupado.

**Parar si** el cron no se ejecuta, `PHP_BIN` no existe, o aparece
`pcntl` / `Call to undefined function pcntl_*`. En ese último caso, regístralo
como riesgo: quitar `--timeout=240` exige un commit, no una edición en el
servidor.

### 11.2 Hosting con cron mínimo de 5 minutos

Si el proveedor no permite cron cada minuto, se usa un script **propio del
servidor** (fuera de Git), por ejemplo `APP/bot_runner.sh`, que durante unos
260 s repite `queue:work --stop-when-empty` con pausas de 15 s:

```
*/5 * * * * /bin/bash APP/bot_runner.sh
```

Requisitos obligatorios del script:

- **Lock** (por PID o `flock`): si el ciclo anterior sigue vivo, el nuevo sale
  sin hacer nada.
- **`--timeout=240`** en `queue:work`. Un mensaje puede encadenar varias
  llamadas a la IA y, con el respaldo entre fuentes, esperar 25 s por cada
  fuente que no responda. Con un timeout corto (p. ej. 60) el worker corta el
  job a medias y la cola lo reejecuta completo: tools y respuestas duplicadas.
- **`--tries=1`** y **sin `--force`** (en mantenimiento no se procesa nada).
- En `.env`: **`DB_QUEUE_RETRY_AFTER=300`** (mayor que el timeout), seguido de
  `PHP84 artisan optimize`.

Verificación:

```bash
grep -n -- '--timeout' APP/bot_runner.sh                     # --timeout=240
PHP84 artisan tinker --execute="echo config('queue.connections.database.retry_after'), PHP_EOL;"   # 300
tail -n 15 APP/storage/logs/cron_debug.log                   # ciclos "Ejecutando worker..." sin errores
```

- Con varios proyectos en la misma cuenta, cada uno tiene su línea de cron y su
  script: verificar siempre la ruta de **este** proyecto.
- Latencia: normalmente unos segundos; hasta ~1 min si el mensaje llega justo
  entre dos ciclos.
- El script no se actualiza con `git pull`: cualquier cambio de estos valores
  se hace a mano en el servidor.

---

## 12. Webhook de Meta

1. En la app de Meta, ve a WhatsApp → Configuración → Webhook:
   - **Callback URL:** `https://<subdominio>/api/whatsapp/webhook`
   - **Verify token:** el valor exacto de `META_VERIFY_TOKEN`.
2. Pulsa *Verificar y guardar*. Meta llama a `GET …/webhook?hub.mode=subscribe…`
   y espera el challenge.
3. Suscribe el campo **messages**.
4. Asocia la WABA de pruebas a la app, si no estaba asociada.

**Verificación:**

- Meta acepta la verificación.
- Desde un número de prueba **autorizado**, envía «hola» al número central.
- Comprueba que llega el POST: en el log aparece la entrada, o en la base de
  datos un registro nuevo en `whatsapp_messages`.
- Comprueba que el cron procesa el job (la tabla `jobs` vuelve a 0).
- Comprueba que llega la respuesta al teléfono.

**Parar si:**

- Meta no verifica: revisa la URL, el token, el SSL y `config:cache`.
- Los POST devuelven 403: el `META_APP_SECRET` no coincide con el de la app.
- El job queda en `failed_jobs`: revisa la excepción y no reintentes en bucle.

---

## 13. Datos de prueba (desde el panel; no se usan datos reales)

1. **Plantillas** de WhatsApp aprobadas por Meta para el número de pruebas.
   Regístralas en el panel con `meta_status` en aprobada y el `purpose`
   correspondiente (por ejemplo, la del informe).
2. **Taller de prueba:** Tiendas → Crear (asistente). En el repetidor de
   encargados, añade el teléfono del mecánico de prueba.
3. **Suscripción** activa: en el taller, pestaña Suscripciones.
4. **Propietario de prueba** (escenario de dueño):
   ```bash
   PHP84 artisan tinker --execute="app(App\Services\Identity\IdentityService::class)->registerOwner('<57XXXXXXXXXX>');"
   ```
   Usa **solo** números propios del equipo, registrados como destinatarios de
   prueba en Meta si el número está en modo de desarrollo.

---

## 14. Actualización por commit (cada nueva versión)

Requisito: la preparación local (sección 1) está hecha y el commit está en
`origin/main`. Si la versión trae un anexo propio (por ejemplo el **Anexo A**),
se sigue **antes** de este procedimiento.

```bash
cd APP
NEW=<commit a desplegar>

# 14.1 Pre-chequeos (no cambian nada)
git status --porcelain                         # debe estar VACÍO
PREV=$(git rev-parse HEAD)
git fetch origin main
git merge-base --is-ancestor "$NEW" origin/main && echo "OK: $NEW está en main"
git log --oneline "$PREV..$NEW"                # lo que entra
git diff --name-only "$PREV" "$NEW" -- database/migrations   # migraciones nuevas
git diff --name-only "$PREV" "$NEW" -- composer.lock          # ¿cambian dependencias?
echo "$(date -u +%FT%TZ) $PREV -> $NEW" >> ~/wpbotvehiculos-deploys.log

# 14.2 Despliegue
PHP84 artisan down --retry=60 --secret="<valor-aleatorio-largo>"
git checkout --detach "$NEW"
PHP84 $(which composer) install --no-dev --optimize-autoloader --no-interaction
PHP84 artisan migrate:status                   # las "Pending" deben ser exactamente las de 14.1
PHP84 artisan migrate --force
PHP84 artisan optimize:clear && PHP84 artisan config:cache && PHP84 artisan route:cache && PHP84 artisan view:cache && PHP84 artisan filament:optimize
PHP84 artisan queue:restart
test -f public/build/manifest.json && echo "OK build"

# 14.3 Verificación con el sitio aún en mantenimiento
#  - En el navegador: https://<subdominio>/<valor-aleatorio-largo> (cookie de
#    paso), luego el panel: Configuración Plataforma y Estado del Sistema.
#  - Los workers siguen pausados y Meta recibe 503 (reintenta después).

PHP84 artisan up
```

Durante el mantenimiento los webhooks reciben 503 y Meta los reintenta más
tarde; mantener la ventana lo más corta posible.

**Parar (y revertir, sección 16) si:** `git status` no está vacío al empezar,
el commit no está en `main`, `git checkout` falla, `composer install` falla,
`migrate:status` muestra pendientes distintas de las esperadas, una migración
falla, falta `public/build/manifest.json`, o `/up` no responde 200.

---

## 15. Conversión de una instalación existente (SFTP) a Git — una sola vez

Se clona en una carpeta nueva junto a la actual y se intercambian los nombres.
La ruta `APP/public` del document root no cambia, y la instalación anterior
queda intacta para volver atrás con un `mv`.

```bash
cd ~
COMMIT=<commit a desplegar>
git clone --branch main REPO wpbotvehiculos.git-new
cd wpbotvehiculos.git-new && git checkout --detach "$COMMIT" && cd ~

# Datos y configuración que NO están en Git (se copian; el original no se toca)
cp -p APP/.env wpbotvehiculos.git-new/.env
cp -a APP/storage/app/.  wpbotvehiculos.git-new/storage/app/
cp -a APP/storage/logs/. wpbotvehiculos.git-new/storage/logs/

cd wpbotvehiculos.git-new
PHP84 $(which composer) install --no-dev --optimize-autoloader --no-interaction
chmod -R u+rwX,go-rwx storage bootstrap/cache && chmod 600 .env
git status --porcelain      # vacío

# Intercambio (con el sitio en mantenimiento). El estado de mantenimiento vive
# en storage/framework/down de CADA carpeta: se activa en las dos, con el mismo
# secreto; si no, la carpeta nueva quedaría abierta antes de migrar.
cd ~
SECRET=$(openssl rand -hex 24)
PHP84 APP/artisan down --retry=60 --secret="$SECRET"
PHP84 wpbotvehiculos.git-new/artisan down --retry=60 --secret="$SECRET"
mv APP APP.prev-sftp && mv wpbotvehiculos.git-new APP
cd APP
# Si este commit trae migraciones o un anexo, seguir 14.2 desde `migrate:status`.
PHP84 artisan optimize:clear && PHP84 artisan config:cache && PHP84 artisan route:cache && PHP84 artisan view:cache && PHP84 artisan filament:optimize
PHP84 artisan queue:restart
PHP84 artisan up
```

Si la línea de cron apuntaba a `APP/deploy/queue-worker.sh`, sigue siendo
válida (misma ruta). Un script propio del servidor (11.2) no está en Git:
copiarlo también a la carpeta nueva antes del intercambio. Si el script se había editado en el servidor (p. ej.
`PHP_BIN`), pasar ese valor a la línea de cron (sección 11).

**Volver atrás** (si algo falla antes de migrar): `artisan down` en la nueva,
`mv APP APP.git-failed && mv APP.prev-sftp APP`, `artisan up`. Si ya se migró,
primero revertir las migraciones nuevas (16.2) desde la carpeta nueva.

`APP.prev-sftp` se borra solo cuando la nueva versión lleve unos días estable.

---

## 16. Reversión por commit

### 16.1 Versión sin migraciones nuevas

```bash
cd APP
PREV=<commit anterior, de ~/wpbotvehiculos-deploys.log>
PHP84 artisan down --retry=60
git checkout --detach "$PREV"
PHP84 $(which composer) install --no-dev --optimize-autoloader --no-interaction
PHP84 artisan optimize:clear && PHP84 artisan config:cache && PHP84 artisan route:cache && PHP84 artisan view:cache && PHP84 artisan filament:optimize
PHP84 artisan queue:restart
PHP84 artisan up
```

### 16.2 Versión con migraciones nuevas

Las migraciones se revierten **antes** de volver al código anterior (los
`down()` están en el código nuevo):

```bash
cd APP
PHP84 artisan down --retry=60
PHP84 artisan migrate:status                 # identificar las de la versión a revertir (último batch)
PHP84 artisan migrate:rollback --step=<N> --force   # N = número de migraciones de esa versión
git checkout --detach "$PREV"
# … continuar como en 16.1 (composer, cachés, queue:restart, up)
```

- Revertir una migración **borra** las columnas o tablas que creó y sus datos.
  Antes, exportar esas tablas desde phpMyAdmin si contienen datos útiles.
- Prohibido `migrate:reset`, `migrate:refresh` o `migrate:fresh`.

---

## 17. Retirar el entorno

El entorno es independiente. Para retirarlo:

1. Elimina la entrada de cron.
2. Desuscribe el webhook en Meta.
3. Apunta el subdominio a una página vacía.

No hay datos de producción involucrados.

---

## Anexo A — Versión «configuración central de WhatsApp e IA»

Migración nueva: `2026_12_11_000001_add_central_whatsapp_credentials_to_platform_settings`
(columnas `wa_*` y de verificación en `whatsapp_platform_settings`, tabla
`platform_setting_audits`). No modifica datos existentes.

### A.1 Qué fuente se usará tras migrar

| Bloque | Regla |
|---|---|
| WhatsApp | Panel si tiene Phone Number ID **y** Access Token; si no, `WHATSAPP_*` del `.env`. Si Meta rechaza de forma definitiva el token del panel (401/403 o código 190), se repite **una vez** con el token del `.env` solo si tiene el **mismo** Phone Number ID (`WHATSAPP_CREDENTIAL_FALLBACK` / `…_BLOCKED` en el log). Nunca ante timeout, red, 429 o 5xx. Tras migrar, las columnas nacen vacías → **`.env`, sin cambios**. |
| IA | Cadena en cada mensaje (una fuente que falla no se reintenta en el resto de ese mensaje): panel (fila `id=1`, si tiene `openai` + modelo + API key descifrable) → `AI_PRIMARY_*` → `AI_FALLBACK_*`. Del `.env` solo entran fuentes OpenAI (`name=openai`, `base_url=https://api.openai.com/v1`); otras quedan deshabilitadas (`AI_PROVIDER_NOT_ENABLED`). Se pasa a la siguiente ante credencial rechazada, modelo inexistente, 429, 5xx, timeout o respuesta inválida (`AI_FALLBACK` en el log, con fuente y causa); no ante solicitudes inválidas (400/413/422). |

El riesgo está en la IA: una fila `id=1` heredada con OpenAI completo **pasa a
intentarse primero**, antes que `AI_PRIMARY_*`. Si su key es rechazada, la
petición sigue con `AI_PRIMARY_*` (un intento fallido por petición); si es
válida, la IA responde con el modelo y la key heredados. Con el código actual
del servidor, esa fila solo se usa cuando `AI_PRIMARY_API_KEY` está vacía.

### A.2 Inspección previa (solo lectura, ANTES de desplegar)

1. **Base de datos:** ejecutar `deploy/sql/inspect-platform-settings.sql`
   (consultas 1 y 2) en phpMyAdmin. Anotar `ai_provider`, `ai_model`,
   `ia_completa` y `se_activaria_tras_migrar`.
2. **`.env` del servidor, sin mostrar secretos** (solo indica si hay valor):

   ```bash
   cd APP
   for k in AI_PRIMARY_API_KEY AI_FALLBACK_API_KEY; do
     printf '%s con valor: ' "$k"; grep -cE "^${k}=[\"']?[^\"'[:space:]]" .env
   done
   grep -E '^AI_(PRIMARY|FALLBACK)_(NAME|BASE_URL|MODEL)=|^AI_OPENAI_BASE_URL=' .env
   ```

### A.3 Decisión

| `se_activaria_tras_migrar` | `AI_PRIMARY_API_KEY` con valor | IA hoy | IA tras migrar | Acción |
|---|---|---|---|---|
| 0 | 1 | `.env` | `.env` | Continuar. |
| 0 | 0 | ninguna (o fila no OpenAI ignorada) | ninguna | Continuar solo si es lo esperado; si no, configurar la IA tras desplegar. |
| 1 | 0 | fila del panel | fila del panel | Continuar (sin cambio). |
| **1** | **1** | **`.env`** | **fila del panel** | **Cambio de comportamiento.** Decidir antes (A.4). |

Además:

- Si `AI_PRIMARY_NAME` o `AI_PRIMARY_BASE_URL` existen y **no** son `openai` /
  `https://api.openai.com/v1` (o `AI_OPENAI_BASE_URL` difiere de ese valor), el
  principal del `.env` quedará deshabilitado. **Abortar** y corregir el `.env`
  primero, salvo que la fila del panel vaya a tomar el control (caso 1/1 o 1/0).
- Si `AI_FALLBACK_API_KEY` tiene valor y `AI_FALLBACK_NAME` no es `openai`, el
  respaldo quedará deshabilitado (comportamiento esperado). Anotarlo.

### A.4 Caso 1/1: activar o no la fila heredada, sin ventana de exposición

No hay ningún cambio automático: el responsable decide. Se usa el modo
mantenimiento con `--secret`, en el que los workers **no procesan jobs**, de
modo que ningún mensaje se atiende con la fila heredada antes de decidir.

1. Seguir 14.1–14.2 normalmente (incluida la migración), **sin** `artisan up`.
2. Entrar con la cookie de paso al panel → **Configuración Plataforma**.
   - «Configuración activa» de IA dirá «Panel — ChatGPT (OpenAI) / `<modelo>`».
   - Pulsar **Probar IA** (prueba la fila heredada).
3. Elegir:
   - **Usar la fila heredada:** solo si el modelo es el deseado y la prueba da
     «conexión correcta». Continuar con `artisan up`.
   - **Seguir con el `.env`:** pulsar **Usar IA del .env** (requiere la
     autorización expresa del responsable: borra de la fila `id=1` proveedor,
     modelo y API key; el `.env` no se toca y queda auditado). Comprobar que
     «Configuración activa» dice «.env del servidor». Luego `artisan up`.
   - **Indeciso o la prueba falla por credencial:** revertir (16.2) y
     resolver antes de reintentar.

### A.5 Condiciones de aborto específicas de esta versión

Abortar **antes de migrar** si:

- La consulta A.2 no se pudo ejecutar o muestra más de una fila con datos de IA
  y no está claro cuál es la `id=1`.
- El caso es 1/1 y no hay un responsable disponible para decidir A.4 durante la
  ventana de mantenimiento.
- El principal del `.env` no es OpenAI y la fila no va a tomar el control
  (quedaría sin IA).
- Se prevé rotar `APP_KEY`: la API key de la fila no se podría descifrar y se
  usaría el `.env` (no rotarla en este despliegue).

Abortar **después de migrar** (revertir con 16.2, `--step=1`) si:

- «Probar IA» de la configuración activa devuelve «credencial rechazada» o
  «configuración incorrecta» y no se resuelve con A.4.
- «Probar WhatsApp» (fuente `.env`) devuelve «credencial rechazada»: no es un
  efecto de esta versión, pero no se debe abrir el sitio así.
- Aparecen errores en `storage/logs/laravel-*.log` al abrir el panel.

Tras `artisan up`: comprobar **Estado del Sistema** (WhatsApp e IA en
«✅ Conectado» después de las pruebas) y enviar un «hola» de prueba.
