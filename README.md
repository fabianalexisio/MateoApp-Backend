# MateoApp · motor

Motor de MateoApp: API y reglas de negocio Laravel para una plataforma escolar que atiende varios colegios. El Catálogo central administra colegios y autorizaciones; cada colegio tiene bases Gestión y LCD separadas.

- `backend/`: aplicación, pruebas, configuración de ejemplo y dependencias fijadas.
- `database/`: esquemas y cambios SQL revisables para Catálogo, Gestión y LCD.
- `docs/`: documentación técnica seleccionada. La wiki complementa este repositorio.

La instalación utiliza `backend/.env.example` como plantilla. Nunca subir `.env`, claves, datos reales ni archivos privados. La configuración de bases, las migraciones y la operación deben validarse en una instalación aislada antes de usarse con un colegio real. El código y los esquemas no acreditan cumplimiento EDE ni LCD.

La API local de docentes por curso y asignatura requiere la actualización 031 de Gestión. Sus cambios de estado son históricos desde la instalación, sin reconstruir datos anteriores; la interfaz y la validación con MariaDB quedan pendientes. Véase `docs/catalog-api.md`.

La asociación de espacios de Parvularia a ámbitos requiere la actualización 032 de cada Gestión. Identificar cada base y verificar un respaldo restaurable antes de aplicarla; ejecutar el archivo de comprobación antes y después. Los espacios existentes quedan sin ámbito para revisión y conservan sus vínculos. Para revertir, detener escrituras, preservar los cambios posteriores y restaurar respaldo y código compatibles. Se aplicó y verificó en dos bases Gestión; se exportaron copias SQL previas y la prueba de restauración está pendiente.
