-- Aplicar solo al Catálogo confirmado y respaldado; no selecciona una base.
-- Los usuarios existentes conservan su correo. Un nombre de usuario identifica
-- una sola cuenta en toda la plataforma y no representa una dirección de correo.
ALTER TABLE users
  MODIFY COLUMN email VARCHAR(191) NULL,
  ADD COLUMN username VARCHAR(80) CHARACTER SET ascii COLLATE ascii_general_ci NULL AFTER email,
  ADD UNIQUE KEY users_username_unique (username);
