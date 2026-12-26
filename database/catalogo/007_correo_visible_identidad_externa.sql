-- MateoApp: correo confirmado para reconocer una identidad externa propia.
-- Destino: únicamente la BD Catálogo ya respaldada y seleccionada en phpMyAdmin.
-- No crea ni selecciona bases, no inserta usuarios, correos, tokens ni toca Gestión/LCD.
-- Laravel cifra el valor antes de guardarlo. El correo no es llave de acceso y
-- sólo se devuelve a la misma persona autenticada que posee la identidad.
-- Hostinger usa MariaDB 11.8+, donde ADD COLUMN IF NOT EXISTS es idempotente.

ALTER TABLE user_auth_identities
    ADD COLUMN IF NOT EXISTS email_encrypted LONGTEXT NULL AFTER subject_fingerprint;
