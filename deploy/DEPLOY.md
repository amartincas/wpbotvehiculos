# Despliegue manual — entorno de pruebas (staging) en hosting compartido

Objetivo: un entorno **independiente** para la validación E2E supervisada. Tiene
su propio subdominio, su propia base de datos, su propio número de WhatsApp de
pruebas y sus propias credenciales. No reutiliza nada de otros proyectos
alojados en la misma cuenta.

Cada paso trae una **verificación** y unas **condiciones de parada**. Si una
verificación falla, no se continúa: se anota el resultado y se corrige antes de
seguir.

Convenciones usadas en este documento:

- `PHP84`: binario PHP 8.4 del servidor. En CloudLinux suele ser
  `/opt/alt/php84/usr/bin/php`.
- `APP`: carpeta del proyecto en el servidor, por ejemplo
  `/home/<usuario>/wpbotvehiculos`. Debe estar **fuera** de `public_html`.

---

## 0. Requisitos previos (verificar ANTES de subir nada)

| # | Requisito | Cómo verificar | Parar si… |
|---|-----------|----------------|-----------|
| 0.1 | Acceso SSH a la cuenta | `ssh <usuario>@<host>` | No hay SSH. Sin SSH no hay composer, migraciones ni cron fiable. |
| 0.2 | PHP **8.4** en CLI | `ls /opt/alt/php84/usr/bin/php && /opt/alt/php84/usr/bin/php -v` | No existe PHP 8.4. El lock exige ≥ 8.4 y `platform_check` lo bloquea. |
| 0.3 | Extensiones de PHP 8.4 (CLI y web) | `PHP84 -m` | Falta alguna obligatoria (ver la lista de abajo). |
| 0.4 | Composer ejecutable con PHP 8.4 | `PHP84 $(which composer) -V` | Composer no corre con 8.4. |
| 0.5 | MySQL ≥ 8.0 o MariaDB ≥ 10.6 | En phpMyAdmin: `SELECT VERSION();` | La versión es menor: la cola usa `SKIP LOCKED`. |
| 0.6 | Cron cada minuto permitido | Panel → Cron Jobs | El proveedor solo permite intervalos de 5 min o más (ver los riesgos). |
| 0.7 | `flock` disponible | `which flock` | No existe. Habría que adaptar el script. |
| 0.8 | Salida HTTPS hacia `graph.facebook.com`, `api.openai.com` y `api.x.ai` (este último solo si se usa el respaldo) | `curl -sS -o /dev/null -w "%{http_code}\n" https://graph.facebook.com/` y `curl -sS -o /dev/null -w "%{http_code}\n" https://api.openai.com/v1/models` (devuelve 401 sin clave, y eso es correcto) | Timeout o error de conexión: hay un firewall saliente. |
| 0.9 | Subdominio con SSL válido | Navegador → `https://<subdominio>` sin aviso de certificado | No hay SSL. Meta exige HTTPS válido para el webhook. |
| 0.10 | Margen de inodos | Panel → estadísticas, o `quota -s` | Quedan menos de unos 20.000 inodos libres. `vendor` sin paquetes dev ocupa unos 10–12 k archivos. |
| 0.11 | Credenciales de Meta **de pruebas** | App de Meta, número de pruebas, WABA, token permanente | No existen, o pertenecen a otro proyecto. |
| 0.12 | Clave de IA exclusiva para este entorno | — | No existe. Si se van a probar audios, debe ser una clave de **OpenAI**. |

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

## 1. Preparación local (en la máquina de desarrollo)

```bash
php artisan test        # debe terminar sin fallos
npm ci && npm run build # genera public/build/manifest.json y public/build/assets/*
php artisan migrate:status   # localmente, todas en "Ran"
```

Prepara el paquete que vas a subir.

**Subir:**

- `app/`, `bootstrap/` (sin el contenido de `bootstrap/cache/*.php`), `config/`,
  `database/migrations/`, `database/seeders/`, `database/factories/`
- `lang/` (si existe), `public/` (incluidos `build/`, `css/`, `js/`, `fonts/`
  y `.htaccess`), `resources/`, `routes/`
- `artisan`, `composer.json`, `composer.lock`, `deploy/`
- `storage/` con **solo la estructura de carpetas**: `app/`, `framework/cache`,
  `framework/sessions`, `framework/views`, `logs/`, cada una vacía o con su
  `.gitignore`

**No subir:**

- `.env` local, `.env.backup`, `.env.production`
- `vendor/` (se instala en el servidor sin paquetes de desarrollo)
- `node_modules/`
- `tests/`, `phpunit.xml`, `.phpunit.cache`
- `database/database.sqlite`
- `storage/logs/*.log`, `storage/framework/{cache,sessions,views}/*`
- `bootstrap/cache/*.php`
- `.git/`, `.idea/`, `.vscode/`, `.claude/`

Verificación: `public/build/manifest.json` existe dentro del paquete.

**Parar si** los tests fallan o el build no genera `manifest.json`.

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
funciona después del paso 6; antes, el 500 es esperable. En ningún caso debe
mostrarse un listado de archivos ni el código PHP.

**Parar si** `https://<subdominio>/.env` o `https://<subdominio>/composer.json`
responden con contenido. Eso significa que el document root está mal.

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

## 4. Subir archivos

Sube el paquete del paso 1 a `APP` por SFTP o por el administrador de archivos
(si es un zip, descomprímelo en el servidor).

**Verificación:**

```bash
cd APP
ls artisan composer.lock public/index.php public/build/manifest.json
```

**Parar si** falta alguno de esos archivos.

---

## 5. `.env`

```bash
cd APP
cp deploy/env.staging.example .env
chmod 600 .env
```

Edita `.env` y completa los valores marcados con `<…>` (ver la tabla del
informe o los comentarios del propio archivo). Importante:

- `APP_ENV=staging` y `APP_DEBUG=false`.
- `APP_URL` debe ser la URL `https://` exacta del subdominio.
- `DB_*` deben apuntar a la base de datos del paso 3.
- `APP_KEY` se deja **vacía** por ahora (paso 7).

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
```

**Parar si** aparece `Your Composer dependencies require a PHP version ">= 8.4.0"`
(se usó otro PHP) o falta alguna extensión.

---

## 7. `APP_KEY` (solo en la primera instalación)

```bash
grep -q '^APP_KEY=base64:' .env && echo "YA EXISTE — no regenerar" || PHP84 artisan key:generate --force
```

Solo se genera si está vacía. Regenerarla después invalida las sesiones y
cualquier dato cifrado: `SESSION_ENCRYPT` y los campos `encrypted` del modelo
`WhatsAppPlatformSetting`.

---

## 8. Migraciones (en la base de datos NUEVA)

```bash
PHP84 artisan migrate:status    # debe listar las 57 migraciones como "Pending"
PHP84 artisan migrate --force
PHP84 artisan migrate:status    # las 57 en "Ran"
```

- Prohibido usar `migrate:fresh`, `migrate:refresh` o `migrate:reset`.
- No se ejecuta `db:seed`: el `DatabaseSeeder` solo crea un usuario de fábrica
  para pruebas locales.

**Verificación:** en phpMyAdmin existen `jobs`, `failed_jobs`, `cache`,
`sessions`, `users`, `stores`, `work_orders`, `work_order_drafts` y las demás
tablas, todas con motor InnoDB.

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
- `https://<subdominio>/admin/login` muestra el login con estilos (si falta CSS,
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

**Verificación:** inicia sesión en `/admin` y abre **Estado del sistema**. Debe
mostrar la configuración de Meta y de IA y la cola con 0 jobs fallidos.

---

## 11. Cola: cron cada minuto

```bash
chmod +x APP/deploy/queue-worker.sh
# Si PHP 8.4 no está en /opt/alt/php84/usr/bin/php, editar PHP_BIN en el script.
bash APP/deploy/queue-worker.sh; echo "exit=$?"; tail -n 5 APP/storage/logs/queue-worker.log
```

Añade esta entrada en el panel (Cron Jobs):

```
* * * * * /bin/bash APP/deploy/queue-worker.sh >/dev/null 2>&1
```

No hace falta `schedule:run`: el proyecto no define tareas programadas.

**Verificación:** después de 2–3 minutos, `storage/logs/queue-worker.log` no
muestra errores y la tabla `jobs` sigue vacía.

Para comprobar que no hay solapamiento, ejecuta el script dos veces seguidas.
La segunda debe salir enseguida porque `flock` está ocupado.

**Parar si** el cron no se ejecuta, `PHP_BIN` no existe, o aparece
`pcntl` / `Call to undefined function pcntl_*`. En ese último caso, quita
`--timeout=240` del script y regístralo como riesgo.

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

## 13. Datos de prueba (desde el panel `/admin`; no se usan datos reales)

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

## 14. Reversión

El entorno es independiente. Para retirarlo:

1. Elimina la entrada de cron.
2. Desuscribe el webhook en Meta.
3. Apunta el subdominio a una página vacía.

No hay datos de producción involucrados.

## Actualizaciones posteriores (nueva versión del código)

```bash
cd APP
PHP84 artisan down
# subir archivos cambiados (y public/build si cambió el frontend)
PHP84 $(which composer) install --no-dev --optimize-autoloader --no-interaction
PHP84 artisan migrate --force
PHP84 artisan optimize:clear && PHP84 artisan config:cache && PHP84 artisan route:cache && PHP84 artisan view:cache && PHP84 artisan filament:optimize
PHP84 artisan queue:restart
PHP84 artisan up
```
