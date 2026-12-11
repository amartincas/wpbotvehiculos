-- ============================================================================
-- Inspección de SOLO LECTURA de la configuración de plataforma (MySQL/MariaDB).
--
-- - Nunca selecciona secretos: ai_api_key, wa_access_token y wa_verify_token
--   solo se evalúan como "¿tiene valor?" (1/0).
-- - Ejecutar en phpMyAdmin o `mysql` sobre la base de la aplicación.
-- - START TRANSACTION READ ONLY hace que cualquier escritura falle.
-- - La aplicación solo usa la fila id = 1.
-- ============================================================================

START TRANSACTION READ ONLY;

-- 1) Columnas presentes (indica si la migración 2026_12_11_000001 ya corrió).
SELECT COLUMN_NAME
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME = 'whatsapp_platform_settings'
ORDER BY ORDINAL_POSITION;

-- 2) ANTES de migrar: configuración de IA heredada.
--    (Antes de la migración no existe configuración de WhatsApp en la BD.)
SELECT
    id,
    NULLIF(ai_provider, '')                                      AS ai_provider,
    NULLIF(ai_model, '')                                         AS ai_model,
    (COALESCE(ai_api_key, '') <> '')                             AS ai_key_guardada,
    (COALESCE(ai_provider, '') <> ''
        AND COALESCE(ai_model, '') <> ''
        AND COALESCE(ai_api_key, '') <> '')                      AS ia_completa,
    (ai_provider = 'openai')                                     AS proveedor_habilitado,
    (id = 1
        AND ai_provider = 'openai'
        AND COALESCE(ai_model, '') <> ''
        AND COALESCE(ai_api_key, '') <> '')                      AS se_activaria_tras_migrar,
    updated_at
FROM whatsapp_platform_settings
ORDER BY id;

-- 2b) Solo si la consulta 1 lista `wa_verify_token` (dato heredado sin uso):
-- SELECT id, (COALESCE(wa_verify_token, '') <> '') AS verify_token_heredado
-- FROM whatsapp_platform_settings ORDER BY id;

COMMIT;

-- ----------------------------------------------------------------------------
-- 3) DESPUÉS de migrar (ejecutar por separado): estado completo sin secretos.
-- ----------------------------------------------------------------------------
-- START TRANSACTION READ ONLY;
-- SELECT
--     id,
--     NULLIF(ai_provider, '')                                         AS ai_provider,
--     NULLIF(ai_model, '')                                            AS ai_model,
--     (COALESCE(ai_api_key, '') <> '')                                AS ai_key_guardada,
--     (COALESCE(wa_phone_number_id, '') <> '')                        AS wa_phone_number_id_guardado,
--     (COALESCE(wa_access_token, '') <> '')                           AS wa_token_guardado,
--     (COALESCE(wa_phone_number_id, '') <> ''
--         AND COALESCE(wa_access_token, '') <> '')                    AS whatsapp_panel_completo,
--     wa_check_status, wa_checked_at,
--     ai_check_status, ai_checked_at,
--     updated_at
-- FROM whatsapp_platform_settings
-- ORDER BY id;
-- SELECT section, action, changed_fields, user_id, created_at
-- FROM platform_setting_audits ORDER BY id DESC LIMIT 20;
-- COMMIT;
