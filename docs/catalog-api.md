# API del Catálogo — versión 1

La revisión de nóminas SIGE históricas (`POST .../enrollment/historical-reports/preview`) devuelve `duplicate_students`, `conflicting_students`, `duplicate_count`, `duplicate_headers` y `duplicate_rows` con las filas originales implicadas. Contienen datos personales y se devuelven solo al administrador autorizado del colegio, con respuesta privada sin caché. `POST .../enrollment/historical-reports` requiere el archivo y su `sha256` revisado; ante duplicados requiere también `accept_duplicates_excluded=1`. Las filas equivalentes cuentan una vez y las identidades con datos contradictorios quedan fuera. La descarga de esas filas se construye localmente en el navegador. Esta operación solo actualiza el histórico y no requiere ni crea matrícula operativa; véase el diseño de matrícula.

La API local de previsualización, conciliación e importación de prematrícula y sus requisitos se describen en Prematrícula. Está deshabilitada por defecto; la confirmación del apoderado y la matrícula definitiva siguen pendientes.

**Estado:** las funciones de Catálogo se han probado localmente con SQLite y desplegado para pruebas; los endpoints nuevos de organización académica están implementados localmente y pendientes de publicación e integración con MariaDB. El propietario informó una prueba completa de login, identidad y logout con la cuenta real. Prefijo: `/api/v1/catalog`. Las rutas API responden JSON, salvo las navegaciones OAuth que redirigen al proveedor o a un relé fijo.

## Autenticación y autorización

La API usa sesión HTTP del mismo origen, no tokens Bearer. El cliente obtiene una cookie de sesión y un token CSRF con `GET /csrf`, y envía `X-CSRF-TOKEN` en cada `POST`, `PUT`, `PATCH` o `DELETE`, junto con la cookie. `POST /login` acepta `email` y `password`; está limitado por IP y combinación IP/correo. El login regenera la sesión **y el token CSRF**: el cliente debe volver a obtenerlo con `GET /csrf` antes de otra operación de escritura, incluido `POST /logout`. Un token anterior devuelve 419. `POST /logout` invalida la sesión; `GET /me` muestra identidad y si existe el rol de plataforma `superadmin`. `PATCH /me/password` exige `current_password`, `password` y `password_confirmation`.

Las rutas administrativas exigen sesión activa y rol `superadmin`. Las rutas de
identidad externa, preparadas para futuros apoderados y otros perfiles,
requieren solamente que el usuario autenticado esté activo y solo operan sobre
sus propios vínculos. Una membresía escolar, incluso con rol `school_admin`, no
concede acceso al Catálogo administrativo. `401` significa ausencia de sesión;
`403`, cuenta deshabilitada o falta de permiso; `409`, una operación que no es
posible en su estado actual; `422`, datos o transición inválidos; `429`, exceso
de intentos. El backend no acepta un `school_id` como prueba de autorización.

Las peticiones anónimas a `/api/*` deben devolver JSON `401` aun cuando el cliente no envíe `Accept: application/json`; nunca deben redirigir a una ruta de login web. Existe una prueba de regresión para este caso. En Hostinger, HTTP redirige a HTTPS y la cookie de sesión enviada por HTTPS incluye `Secure`, `HttpOnly` y `SameSite`. El propietario informó login e identidad HTTP 200 con rol `superadmin`, logout HTTP 200 y `me` posterior HTTP 401, sin compartir la contraseña.

En el cambio local, `POST /login` sigue recibiendo `email` por compatibilidad: este campo acepta también un nombre de usuario global. `GET /me` devuelve `email` posiblemente nulo y `username` posiblemente nulo. La migración Catálogo 012 es necesaria para los usuarios sin correo y la lectura por nombre de usuario; se ensayó en MariaDB con datos sintéticos y requiere pruebas de integración y restauración. Este cambio no implementa la creación de cuentas de apoderados ni el vínculo de correo.

La consola Kotlin/Wasm de `https://mateoapp.cl/inicio/` usa la API desde un
origen distinto. CORS queda limitado a `https://mateoapp.cl` para
`api/v1/catalog/*`, con credenciales, métodos `GET`, `POST`, `PUT`, `PATCH` y
`DELETE`, `OPTIONS`, y los encabezados `Accept`, `Content-Type`, `X-CSRF-TOKEN` y
`X-Requested-With`. Nunca se permite `*` en estas rutas. El token CSRF viaja
solo en memoria del navegador y el cliente lo vuelve a solicitar después del
login antes de otra mutación. Esta política y sus consecuencias están en la
ADR 0009.

Los clientes Android/API móviles no tienen todavía mecanismo de autenticación
aprobado; **no** deben reutilizar estas sesiones como si fueran tokens móviles.

## Rutas protegidas

### Plugins escolares: Directorio y Usuarios y accesos

`GET /schools/{school}/school-users/memberships/{user_uuid}/access-methods` permite al administrador escolar activo consultar, para una cuenta miembro del mismo colegio, el correo de su cuenta y sus proveedores externos activos con los correos confirmados disponibles. Requiere ambos plugins habilitados; devuelve 404 si la cuenta no pertenece al colegio y registra la consulta sin correos. No expone secretos ni permite modificar métodos. La autorización amplía de manera explícita la decisión 0030; véase decisión 0053.

Las decisiones 0054 y 0055 definen `POST .../access-methods/{provider}/start` para iniciar OAuth; `POST .../access-methods/attempts/{uuid}/confirm` para confirmar el código de ocho dígitos; y `DELETE .../access-methods/{identity_uuid}` para revocar. La sesión administrativa autorizada es suficiente, sin nueva contraseña. Las operaciones comprueban colegio y administrador en cada solicitud; el intento solo lo puede confirmar quien lo inició. Cambian la identidad global de la cuenta. No requieren migración. El flujo con proveedor real está pendiente de verificación.

`DELETE .../access-methods/attempts/{uuid}` permite cancelar un intento delegado propio, con las mismas comprobaciones de colegio, cuenta y administrador. La cancelación y su auditoría se guardan en una transacción.

En desarrollo local, `GET /schools/{school}/school-users/staff` admite `position` (cargo exacto), `role` (rol reconocido) y `category` (`directivos`, `coordinacion`, `docentes`, `apoyo` u `otros`); los filtros se combinan antes de paginar y el rol se busca en membresías del colegio autorizado. Las categorías se calculan desde cargos según la decisión 0045. La respuesta incluye datos de ficha, cargos, vínculo de cuenta y estado de la última invitación del funcionario; no expone un vínculo reservado que aún no corresponda a una membresía del colegio. Una invitación pendiente cuyo plazo transcurrió se devuelve como `expired` sin modificar su registro. `GET /schools/{school}/school-users/memberships` admite `user_uuid` para obtener una membresía de ese colegio. Las mismas autorizaciones y cabeceras privadas siguen vigentes. La edición de ficha y cargos usa el endpoint existente del Directorio. Las pruebas SQLite no sustituyen la verificación con MariaDB ni el recorrido real en navegador.

Las rutas usan sesión y CSRF. Requieren usuario, colegio y membresía activos con rol `school_admin`; un superadministrador global no sustituye esa membresía. Directorio requiere su instalación habilitada; Usuarios y accesos requiere además ambas instalaciones (`directory` y `school-users`) habilitadas y disponibles. La autorización se verifica antes de conectar Gestión. Las respuestas son privadas y no almacenables.

`GET /me/schools` devuelve los colegios activos con membresía y rol reconocidos. Actualmente solo `school_admin` recibe módulos escolares; el resto entra sin módulos hasta adoptar permisos específicos. Usuarios y accesos no aparece si Directorio no está habilitado.

Al crear un colegio, `POST /schools` rechaza con error 422 los códigos reservados `HERRAMIENTAS`, `HORAS-PIE`, `MODULOS` y `ACERCA`. La validación protege rutas públicas y no modifica colegios existentes; las rutas deben habilitarse solo después de verificar que no existan colisiones y publicar la validación.

| Método y ruta | Operación |
| --- | --- |
| `GET /schools/{uuid}/directory/staff` | Lista paginada del personal. |
| `POST /schools/{uuid}/directory/staff` | Crea una persona y su registro de personal. |
| `PUT /schools/{uuid}/directory/staff/{staff_key}` | Actualiza la ficha del personal. |
| `GET /schools/{uuid}/school-users/staff` | Personal y su vínculo explícito con cuenta, paginado. |
| `GET /schools/{uuid}/school-users/memberships` | Membresías, estado y roles del colegio, paginados. |
| `PUT /schools/{uuid}/school-users/staff/{staff_key}/account` | Vincula o desvincula una cuenta ya perteneciente al colegio. |
| `PUT /schools/{uuid}/school-users/memberships/{user_uuid}` | Modifica roles no administrativos y estado de una membresía existente. |

El cambio local pendiente de publicación incorpora `positions` al listado y a la creación y edición de funcionarios. Es una lista de hasta 20 cargos de texto (máximo 120 caracteres cada uno); omitirla en una edición conserva los cargos existentes y enviar una lista vacía los elimina. La ficha, sus cargos y la auditoría se escriben en una transacción de Gestión. Para desplegar este contrato debe existir previamente `gestion_staff_positions` en cada Gestión habilitada; no modifica roles de acceso.

El alta local también acepta `registration_key`, un ULID generado para una solicitud de alta. Repetir la misma clave con los mismos datos devuelve la misma ficha; usarla con otros datos se rechaza. Una invitación local puede recibir `staff_key` para vincular explícitamente la cuenta a esa ficha. El vínculo se recupera al reintentar después de un fallo entre las dos bases; no hay transacción distribuida y la ficha puede existir antes de enviar o aceptar el correo. Las cuentas existentes siguen el flujo explícito de vinculación a membresías, sin asociarlas por coincidencia de correo. Esta ampliación requiere una migración del Catálogo y aún está pendiente de validación de extremo a extremo en MariaDB y de publicación.

La ficha requiere `given_names`; apellidos, documento, fecha de nacimiento, correo y teléfono son opcionales. El documento se expresa con `document_type` y `document_number`, ambos juntos; la interfaz ofrece `rut`, `passport` y `other`, y la API conserva tipos legados válidos. El RUT se valida y normaliza. El documento se comprueba dentro de la Gestión del colegio y su índice único impide duplicados exactos; no se vinculan ni fusionan personas por nombre o correo. Los campos opcionales omitidos en una edición se conservan; enviar `null` los limpia. Las altas usan estado laboral `active`. Datos y auditoría se escriben en una transacción de Gestión.

La vinculación recibe `user_uuid` existente con membresía activa o invitada en el colegio, o `null` para desvincular. Nunca crea una cuenta ni cambia roles por coincidencia; el vínculo y su auditoría se confirman en Gestión. La cuenta y membresía permanecen en Catálogo y sus autorizaciones se verifican en cada solicitud. Una cuenta no puede vincularse a dos funcionarios del mismo colegio. La verificación de membresía y la escritura ocurren en bases distintas: una revocación concurrente no concede acceso, porque la membresía se comprueba nuevamente al acceder.

El administrador escolar puede enviar una invitación con `POST /schools/{school}/school-users/invitations` (`name`, `email`, `roles` con Directivo y/o Equipo de gestión; el cambio local también admite Docente y Funcionario). La persona acepta en `POST /school-invitations/accept` con `token`, `password` y `password_confirmation`; el secreto solo se envía por correo y no se guarda en claro. Se requieren ambos plugins y la membresía administradora activa. Las cuentas ya existentes no se modifican ni vinculan automáticamente. Los roles no conceden aún acceso a módulos. Contrato y límites en decisión 0043.

La actualización de membresía recibe `status` y `roles`; un administrador escolar no puede asignar o quitar `school_admin` ni cambiar el estado de una membresía que lo tenga. Ese control permanece en la consola de plataforma. Los otros roles no conceden todavía acceso a módulos por sí solos. El cambio de membresía y su auditoría se guardan en una transacción del Catálogo. La creación de cuentas sigue en la consola central. `403` deniega autorización, `404` indica recurso inexistente en el colegio, `409` vínculo duplicado, `422` entrada inválida y `503` error de acceso o escritura. No se escriben datos LCD.

### Administración central

| Método y ruta | Función | Entrada principal |
| --- | --- | --- |
| `GET /me/dashboard-preferences` | Preferencias personales del escritorio central | — |
| `PUT /me/dashboard-preferences` | Guardar preferencias personales del escritorio | `schema_version`, `widgets`, `notes`, `appearance`, `profile` |
| `GET /me/avatar-profile` | Leer el avatar central de la persona autenticada | — |
| `PUT /me/avatar-profile` | Elegir MateoApp o foto privada | `kind`, `preset_key` o `console_asset_id` |
| `POST /me/console-assets/{purpose}` | Cargar avatar o fondo personal privado | multipart `image`; `purpose=avatar|background` |
| `GET /me/console-assets/{id}` | Leer bytes de una imagen personal propia | — |
| `DELETE /me/console-assets/{id}` | Retirar una imagen personal propia | — |
| `GET /platform-modules` | Listar catálogo interno de plugins y dependencias | — |
| `GET /schools` | Colegios paginados | — |
| `POST /schools` | Crear colegio en `draft` | `code`, `slug`, `name`; `rbd` opcional |
| `GET /schools/{uuid}` | Detalle de colegio | — |
| `PATCH /schools/{uuid}` | Actualizar nombre, slug o RBD | campos modificados |
| `PATCH /schools/{uuid}/status` | Cambiar estado controladamente | `status` |
| `GET /schools/{uuid}/configuration` | Estados de BD, plugins instalados y catálogo disponible | — |
| `PUT /schools/{uuid}/databases/{purpose}` | Registrar o cambiar una BD escolar | `database_name`; `purpose=gestion|lcd` |
| `PUT /schools/{uuid}/databases/{purpose}/credentials` | Guardar o rotar credenciales cifradas | `driver`, `host`, `port`, `username`, `password` |
| `GET /schools/{uuid}/institutional-logo` | Leer el logo vigente, o 204 si no hay | Solo superadministrador; respuesta privada |
| `POST /schools/{uuid}/institutional-logo` | Importar y versionar el logo | `image` multipart JPEG, PNG o WebP; solo superadministrador |

`GET /me/schools` incluye `can_customize_background` por membresía escolar. Para un apoderado sin rol de personal, las rutas escolares de imágenes y preferencias rechazan cambiar el fondo; la API conserva sus demás ajustes y su fondo anterior.
| `POST /schools/{uuid}/databases/{purpose}/verify` | Comprobar esquema y habilitar una BD escolar | `purpose=gestion|lcd` |
| `PUT /schools/{uuid}/modules/{moduleKey}` | Instalar, habilitar, deshabilitar o configurar un plugin interno | `is_enabled`, `configuration` opcional |
| `GET /schools/{uuid}/module-installation-events` | Historial paginado de cambios de plugins del colegio | — |
| `GET /schools/{uuid}/memberships` | Membresías paginadas | — |
| `PUT /schools/{uuid}/memberships/{userUuid}` | Alta o cambio de membresía | `status`, `roles[]` |
| `GET /users` | Usuarios paginados | — |
| `POST /users` | Crear usuario | `name`, `email`, `password`, `password_confirmation` |
| `PATCH /users/{uuid}/status` | Habilitar/deshabilitar usuario no superadmin | `status` |
| `POST /users/{uuid}/superadmin` | Conceder rol de plataforma | `current_password` de quien concede |
| `GET /audit-events` | Eventos paginados | `school_uuid` opcional |
| `GET /support-sessions` | Sesiones de soporte paginadas | — |
| `POST /support-sessions` | Registrar sesión de consulta por 30 minutos | `school_uuid`, `reason` |
| `POST /support-sessions/{id}/end` | Terminar sesión de soporte | — |

### Acceso y vínculos de identidad externa

Los vínculos requieren sesión activa, pero no el rol `superadmin`, porque el
modelo se reutilizará para cuentas escolares. El acceso externo es anónimo
solo hasta el proveedor y únicamente admite Google o Microsoft que Laravel
declare habilitados y completamente configurados. No crea usuarios, no usa el
correo como llave ni convierte una identidad externa en permiso de plataforma.

| Método y ruta | Función | Entrada principal |
| --- | --- | --- |
| `GET /auth/login/providers` | Listar proveedores de acceso disponibles sin revelar configuración | — |
| `GET /auth/login/{provider}/redirect` | Abrir Google o Microsoft para iniciar sesión con una identidad ya vinculada | `provider` en ruta |
| `GET /me/auth-identities` | Listar identidades propias, intentos abiertos y proveedores habilitados | — |
| `GET /me/auth-identities/{provider}/redirect` | Iniciar en el navegador la redirección segura a Google, Microsoft o Apple | `provider` en ruta |
| `POST /me/auth-identities/link-attempts/{uuid}/confirm` | Confirmar el código enviado al correo entregado por el proveedor | `code` de ocho dígitos |
| `DELETE /me/auth-identities/link-attempts/{uuid}` | Cancelar un intento propio pendiente/devuelto | — |
| `DELETE /me/auth-identities/{uuid}` | Revocar una identidad externa propia, conservando su historial | `current_password` |
| `GET\|POST /auth-identities/{provider}/callback` | Callback OAuth/OIDC desde el proveedor; no acepta un usuario ni retorno de cliente | `code`, `state` del proveedor |

`GET /auth/login/providers` devuelve únicamente las claves `google` y/o
`microsoft` que están habilitadas y tienen configuración válida. Su redirección
está limitada a cinco inicios por minuto por IP y, al excederse, vuelve al relé
fijo de fallo en vez de dejar una página técnica. `GET /me/auth-identities`
devuelve las claves públicas de los proveedores habilitados en
`data.enabled_providers` y, en cada identidad que pertenece a la sesión actual,
su correo confirmado. No entrega configuración OAuth, ID de cliente, sujeto,
tokens ni secretos. El correo está cifrado en la BD y se usa únicamente para
que la persona reconozca la cuenta que va a revocar; no autoriza ni vincula por
coincidencia de correo. La consola usa la lista de proveedores para presentar
solo los que el backend autorizó.

`GET /redirect` debe abrirse como navegación de navegador, no mediante
`fetch`: recibe la sesión actual, crea un intento único y responde con la
redirección del proveedor. El límite es de tres inicios por hora por usuario y
dirección IP. Laravel conserva el valor de `state` solo durante la redirección;
en la base persiste exclusivamente su HMAC. Tras una respuesta OAuth/OIDC
válida, MateoApp compara ese HMAC con el intento pendiente y lo consume una sola
vez. Socialite opera sin estado de sesión para que el callback no dependa de
una cookie temporal entre subdominios. Apple usa además un nonce cifrado,
`Secure`, `HttpOnly` y `SameSite=None` limitado a su callback `POST`; la cookie
de sesión normal conserva `SameSite=Lax`.

El callback es público únicamente para que el proveedor pueda volver al
servidor. Para una vinculación, valida el proveedor y el intento, descarta los
tokens y redirige sólo al relé fijo `FRONTEND_URL/identity-link-return.html`
con `identity-link=check-email` o `identity-link=failed`. Para un acceso, el
`state` temporal se busca por HMAC, se exige una identidad no revocada y una
cuenta activa ya existente, se regenera la sesión Laravel y se redirige a
`FRONTEND_URL/external-login-return.html` con `external-login=success` o
`external-login=failed`. Ambos relés publican solo ese marcador fijo a la
pestaña de trabajo y se cierran; no aceptan `return_url`, usuario ni datos de
contacto del navegador. El correo del proveedor se usa únicamente para
entregar el código de confirmación de una vinculación. La confirmación requiere
la sesión propietaria, el intento propio y un código de ocho dígitos; crea la
identidad recién después de consumirlo. `POST
/me/auth-identities/link-attempts` queda conservado por compatibilidad y
responde `409` sin crear filas: el flujo debe usar `/redirect`.

La revocación exige la contraseña actual de la persona autenticada y admite
únicamente una identidad que le pertenezca. La fila se marca con `revoked_at`;
no se elimina ni se entrega a otra cuenta, por lo que se preservan la
trazabilidad y la protección contra transferencias de identidades. Las
identidades revocadas no aparecen en el listado ni pueden iniciar sesión.

El UUID identifica colegios y usuarios en URLs; los ID internos no se aceptan como autorización. Las respuestas de colegios/usuarios omiten contraseñas y datos internos de BD. La configuración devuelve propósito, estado, versión de esquema y fecha de verificación, **no** alias, nombre de BD, host, puerto, usuario ni contraseña. Para cada plugin instalado devuelve únicamente clave, estado, versión y metadatos publicados del catálogo; sus valores de configuración nunca salen por esta ruta. Crear o modificar una referencia de BD deja su estado en `pending` y borra una verificación anterior.

Las preferencias de escritorio pertenecen al usuario autenticado de plataforma,
no al colegio. `GET` entrega valores seguros por defecto si todavía no existe
una fila y responde con la versión 2. `PUT` valida widgets conocidos, posiciones
acotadas, hasta diez notas de 1.200 caracteres (una nota recién creada puede
tener contenido vacío), tema, efectos, tipografía y la
referencia declarativa de perfil/fondo. Para permitir el reemplazo gradual del
cliente anterior acepta temporalmente v1 como entrada, conserva la apariencia
ya guardada y normaliza la fila a v2. El servidor toma el usuario de la sesión
y rechaza campos, colores, widgets, identificadores y referencias no permitidos.
No acepta `user_id`, `school_id`, datos de conexión ni datos académicos. La
clave `profile` se conserva transitoriamente para clientes antiguos, pero el
avatar actual se administra por separado y no se interpreta desde esa
preferencia.

El perfil de avatar también pertenece exclusivamente a la persona autenticada
con rol `superadmin`. `GET /me/avatar-profile` crea de forma perezosa el
perfil predeterminado `preset/mateo` cuando todavía no existe y devuelve sólo
`kind`, `preset_key`, `console_asset_id` y los presets permitidos. No devuelve
bytes ni una URL pública. `PUT /me/avatar-profile` acepta exactamente una de
estas formas: `{kind:"preset", preset_key:"mateo"}` o `{kind:"uploaded",
console_asset_id:n}`. Para una foto, Laravel exige que el asset esté activo,
sea `purpose=avatar` y pertenezca a la misma persona; el servidor toma el
usuario de la sesión y audita el cambio. Una referencia eliminada, inconsistente
o una selección heredada retirada vuelve de forma segura al avatar MateoApp.

La tabla central `user_console_assets` registra metadatos de avatar y fondo
personales: propietario, finalidad, ruta privada, tipo, tamaño, hash y
dimensiones. Los bytes se almacenan en el disco privado de Laravel, nunca en
`public_html`, base64, `localStorage`, Gestión o LCD. La carga acepta solo
JPEG, PNG o WebP, hasta 5 MB y 4096 × 4096 px; SVG se rechaza. El archivo se
entrega con sesión activa, propiedad comprobada, `Cache-Control: private,
no-store` y `X-Content-Type-Options: nosniff`. Un usuario no puede referenciar,
leer ni eliminar un asset de otra persona ni usar un fondo como avatar. La
selección persistente vive en `user_avatar_profiles`, con una fila única por
usuario; no contiene bytes, rutas privadas, identificadores de colegio ni datos
académicos.

Cada carga o eliminación crea un evento de auditoría con finalidad, tipo,
tamaño y dimensiones, sin ruta ni bytes. Las escrituras de preferencias no
generan un evento de auditoría por cada pulsación para evitar ruido;
`updated_at` conserva la última modificación y el respaldo del Catálogo permite
recuperarlas.

El identificador interno de conexión se genera en el servidor; el cliente no lo controla ni lo recibe. Primero se registra el nombre de BD y luego, en una ruta separada, se envía la configuración de conexión mediante HTTPS. Laravel cifra esa configuración con `APP_KEY` antes de escribirla en `school_database_credentials`; la API nunca la devuelve, ni siquiera a un superadministrador. El registro o rotación de credenciales devuelve la BD a `pending` y crea un evento de auditoría sin incluir secreto, host ni usuario. En Hostinger compartido la política acepta solo MySQL/MariaDB en `127.0.0.1` o `localhost`; evita que esta función se convierta en una conexión arbitraria hacia Internet.

La verificación abre temporalmente esa conexión cifrada, comprueba que corresponde a la BD registrada, exige todas las tablas del esquema v1 y una fila de versión técnica `2026.10.22.2` en `gestion_schema_versions` o `lcd_schema_versions`. Solo entonces cambia el estado a `ready`, guarda la fecha y crea un evento `school.database_verified`. Una falla devuelve `422` genérico, no modifica el estado `pending` y no expone detalles de infraestructura.

Es una barrera técnica inicial antes de usar una BD escolar. La conexión queda purgada al terminar la operación; cada acceso posterior debe resolverla otra vez desde el Catálogo y desde la configuración privada del servidor.

Mientras no exista la interfaz administrativa Kotlin, el backend ofrece
`catalog:configure-school-database` para registrar y cifrar una conexión desde
SSH con contraseña oculta. Es una interfaz operativa del mismo caso de uso, no
una ruta pública adicional; sus requisitos y límites constan en
`operations/alta-colegio.md`. Está publicado en
Hostinger; faltan las pruebas de integración contra las BD escolares reales.

`status` de colegio sigue estas transiciones: `draft → provisioning|archived`; `provisioning → active|suspended|archived`; `active → suspended`; `suspended → active|archived`; `archived` es terminal. Para `active` se exigen las dos BD en `ready` y ambas con `last_verified_at`, resultado de la verificación controlada. Un colegio no debe activarse antes de además configurar sus usuarios, permisos y operación. El flag de módulo `lcd` no equivale a adopción oficial ni a cumplimiento normativo.

Roles escolares aceptados en una membresía: `school_admin`, `school_leadership` (Directivo), `school_management` (Equipo de gestión), `teacher`, `staff`, `guardian`, `student`. Se permiten hasta siete roles distintos simultáneos por membresía. Los dos roles nuevos están implementados localmente y requieren publicación del backend y frontend. Aún no autorizan operaciones académicas. Estados de membresía: `invited`, `active`, `suspended`, `revoked`. La API de soporte solo registra sesiones `read` y no da acceso a datos del colegio; el modo `write` se rechaza.

### Catálogo interno de plugins

Las rutas de plugins son exclusivas de `superadmin`. `GET /platform-modules` devuelve definiciones internas sin secretos ni conexiones: clave, nombre, categoría, descripción, versión, estado, permisos previstos, configuración declarada y dependencias. La consola Kotlin central usa este endpoint únicamente como catálogo de lectura; cuando el estado es `planned`, no expone controles de instalación, activación ni configuración. `GET /schools/{uuid}/configuration` agrega las instalaciones del colegio y el catálogo disponible para que la consola no tenga que mantener una lista distinta.

`PUT /schools/{uuid}/modules/{moduleKey}` solo acepta una clave existente. Al habilitar, Laravel exige estado `available` o `experimental`, dependencias ya activas en **ese mismo colegio** y una configuración que coincida con el esquema declarado. Al deshabilitar conserva la fila y sus datos, pero rechaza la operación si otro plugin activo depende de ella. El endpoint nunca selecciona ni modifica Gestión/LCD. Cada cambio efectivo crea un evento en `module_installation_events` y un registro general de auditoría; el historial se obtiene exclusivamente para el mismo colegio con `GET /schools/{uuid}/module-installation-events`.

## Auditoría y datos sensibles

Las altas, cambios de estado y permisos, configuración, membresías, sesiones y cambios de contraseña se registran en `audit_events` dentro de la misma transacción cuando hay escritura de negocio. Los fallos de validación no crean eventos. El endpoint de auditoría es de solo lectura, paginado y exclusivo del superadministrador. La aplicación no ofrece rutas para borrar eventos.

El alta de usuarios requiere una contraseña inicial comunicada por un canal seguro fuera de esta API; no hay invitaciones por correo ni recuperación de contraseña implementadas. El usuario debe cambiarla al primer acceso por política operativa, aunque todavía no existe una marca técnica de “primer inicio”. Nunca publicar contraseñas, `.env` o credenciales de BD en ejemplos, respuestas ni documentación.

# Categorías del directorio escolar

El rol `asipro` se acepta en invitaciones y membresías, sin conceder módulos automáticamente. Docente PIE es un título de cargo ofrecido por el cliente. La interfaz combina en memoria las respuestas paginadas autorizadas de fichas y membresías; no existe un endpoint nuevo de categorías unificadas. Los filtros de fichas existentes mantienen su contrato. Véase la decisión 0048 para criterios y límites.

El cliente local envía al endpoint existente de Directorio nombres y apellidos separados, tipo y número de documento, correo y cargos. El Catálogo recibe por separado la invitación con el nombre completo y la clave de la ficha; su campo de nombre admite hasta 150 caracteres. La API conserva las validaciones y permisos existentes. Véase la decisión 0051.

Para completar la identidad de una cuenta escolar existente, el cliente crea una ficha y después llama al endpoint escolar de vinculación usando el UUID de esa cuenta; no crea una invitación ni cambia los roles administrativos. Son dos operaciones independientes y el cliente permite reintentar el vínculo. Véase la decisión 0052.

# Organización académica

Para un colegio activo con el plugin `academic-organization` habilitado, un
administrador escolar activo puede consultar `GET /api/v1/catalog/schools/{uuid}/academic-organization`;
crear o actualizar años con `POST .../academic-organization/years` y
`PUT .../academic-organization/years/{yearKey}`; y crear o actualizar cursos
con `POST .../academic-organization/courses` y `PUT .../academic-organization/courses/{courseKey}`.
Las fechas deben pertenecer al año indicado. Los cursos incluyen nombre, nivel,
grado, sección, jornada y cupo opcionales. No se eliminan años ni cursos.
La respuesta incluye `course_days_ready` y `course_days`. Los cursos admiten
`day_type` (`half_day`, `full_day`) y `session_code` (`morning`, `afternoon`,
`evening`, `mixed`), ambos opcionales y asociados al curso del año. Omitir un
campo al actualizar conserva su valor; enviarlo como null lo deja sin definir.
Una versión antigua puede seguir creando y editando cursos si la actualización
007 falta, pero intentar guardar estos campos sin la tabla devuelve 422. El
campo anterior `shift_code` se conserva sin interpretación ni migración
automática. La configuración no asigna horarios ni aplica reglas de carga.
La respuesta incluye `year_settings`, `periods`, `subjects` y `course_subjects`.
`subjects_ready` indica si están presentes la tabla y columna necesarias; si
falta la actualización 006, las listas de asignaturas están vacías y la API
rechaza sus escrituras, manteniendo operativos años y cursos. No sustituye una
verificación exhaustiva de la migración o sus restricciones.
`POST .../academic-organization/subjects` crea y `PUT .../subjects/{subjectKey}`
edita nombre, código opcional, tipo de evaluación, color opcional y estado.
La respuesta `subject_icons_ready` indica la presencia de la columna añadida
por 029. Cuando está disponible, `icon_key` admite una clave del catálogo de
íconos o `null` para selección automática; omitirlo al editar conserva el valor.
Si falta la columna, enviar el campo devuelve 422 y las escrituras anteriores
siguen funcionando. Los íconos son una preferencia visual del colegio y no
constituyen códigos curriculares oficiales.
`preschool_play_icons_ready` indica que el servidor admite los íconos de
espacios de párvulos y existe la columna para guardarlos. Los valores
adicionales de `icon_key` son `preschool_puzzle`, `preschool_blocks`,
`preschool_games`, `preschool_ball`, `preschool_cookie`, `preschool_nature`
y `preschool_animals`. Los clientes anteriores pueden omitirlos.
La respuesta `subject_short_names_ready` indica si Gestión tiene la columna de
la actualización 030. Cuando está disponible, `short_name` admite texto no
vacío de hasta 80 caracteres o `null`; al editar, omitir el campo conserva su
valor. Si falta la columna, enviar el campo devuelve 422; las escrituras de
clientes anteriores siguen funcionando. Es una preferencia visual, no sustituye
el nombre completo ni es un código oficial.
Con la actualización 028, `preschool_curriculum_ready` habilita espacios propios
de Parvularia con `curriculum_scope=preschool`, `assessment_type=none` y una
lista opcional `nuclei` de códigos de `preschool_nuclei`. La respuesta incluye
los vínculos activos en `preschool_subject_nuclei`. Al editar, omitir la lista
conserva los vínculos y una lista vacía los desactiva. El alcance curricular no se cambia.
Los espacios solo se vinculan con cursos de Parvularia; mientras estén activos,
el curso no puede cambiar a otro nivel. El esquema anterior sigue disponible.
Con la actualización 032, `preschool_domain_ready` habilita el campo
`preschool_domain_code` con valores `personal`, `communication` o `environment`.
Al crear un espacio activo, `course_key` opcional lo incorpora a un curso de
Parvularia del mismo colegio en la misma transacción. Los espacios anteriores
quedan sin ámbito hasta revisión y conservan sus núcleos y cursos. Omitir el
campo al editar conserva el valor; un cambio se refleja en todos sus cursos.
La operación requiere autorización escolar y auditoría de Gestión.
`PUT .../courses/{courseKey}/subjects/{subjectKey}` activa o desactiva la
relación por curso; no borra la relación ni requiere docente. El servidor
rechaza asignaturas de otra instalación, nombres o códigos duplicados, la
desactivación con cursos activos y el retiro de una relación con docentes
vigentes o programados cuando falta la actualización 031. Con 031, al desactivar
el vínculo se conservan sus docentes y las transiciones registradas desde su
instalación; al reactivarlo se recuperan. Las acciones requieren administrador escolar y plugin
habilitado y se auditan en transacciones de Gestión. Los años pueden incluir
`regime` (`semester`, `trimester`, `custom`) y `periods` con `name`,
`starts_on` y `ends_on`: dos semestres, tres trimestres o uno a seis períodos
personalizados. Las fechas del año y períodos son opcionales; las fechas
informadas deben pertenecer al año y ser coherentes y no superponerse;
se admiten intervalos entre ellos. Un año existente puede permanecer sin
régimen hasta que se configure, y una actualización antigua que omita períodos
los conserva y no puede dejar sus fechas fuera del año. Las claves existentes
se conservan por orden. Años, períodos y auditoría se guardan en una transacción.
La autorización y el estado del plugin se comprueban antes de abrir Gestión;
la identidad existente de la instalación se contrasta antes de leer o escribir.
Si no existe identidad, la primera creación de año o asignatura inicializa el vínculo solo
si la versión de la base coincide con la verificada en Catálogo. Las escrituras
y su auditoría ocurren en una transacción de la BD escolar.

#### Docentes por curso y asignatura: API local

`subject_status_history_ready` indica si Gestión tiene 031. Sin esa tabla se
rechazan escrituras docentes, copia y cambios de estado de vínculos con docentes;
las operaciones anteriores siguen disponibles. No se reconstruyen estados
anteriores a la actualización.

`PUT .../courses/{courseKey}/subjects/{subjectKey}/teacher` recibe `staff_key`
(ULID o null) y `effective_from`, cierra titulares anteriores el día previo y
registra el nuevo sin borrar historial. `POST .../courses/{courseKey}/subjects/{subjectKey}/replacements`
recibe `staff_key`, `effective_from` y `effective_until`; exige titular distinto
durante todo el período y rechaza reemplazos superpuestos. Las fechas pertenecen
al año del curso y el funcionario debe estar activo. Al terminar el reemplazo
vuelve el titular. Los resultados incluyen `conflicts_checked` y
`schedule_conflicts` sobre horarios publicados, sin bloquear la asignación.

`GET .../courses/{courseKey}/schedule?on=YYYY-MM-DD` devuelve la resolución
por fecha en `teacher_date` y `subject_teachers`, sin reescribir horarios. La
publicación con conflictos requiere confirmar mediante `accept_conflicts: true`;
los solapamientos de clases del mismo curso continúan rechazándose.

`POST .../years/{yearKey}/course-subject-copy` recibe `source_year_key`,
`source_on`, `target_from` y `mappings` con pares `source_course_key` y
`target_course_key`. Sin `preview_hash` devuelve una vista previa y su huella;
reenviar la huella confirma la copia transaccional, o devuelve 409 si cambió la
vista previa. Se copian asignaturas activas y titulares vigentes, sin reemplazos
ni sobrescribir vínculos existentes. Se validan el colegio, el estado de los
funcionarios y la compatibilidad curricular. Quedan pendientes la interfaz y las
pruebas con MariaDB, concurrencia y recorrido publicado.


### Equipos de aula

`GET /schools/{school}/academic-organization/teams` devuelve `ready`, personal,
asignaciones de apoyo y jefaturas y docentes ya registrados. Si falta la tabla
de apoyo, `ready` es falso. `POST .../teams` crea y `PUT .../teams/{key}` actualiza
la fecha de término: reciben `course_key`, `staff_key`, `role_code`
(`pie_teacher`, `pie_professional`, `support`), `effective_from` y
`effective_until` opcional. Las fechas pertenecen al año del curso; no se admiten
períodos superpuestos para la misma persona, curso y función. Cambiar persona,
función o inicio requiere otra asignación. Administrador activo y plugin
habilitado son obligatorios; se comprueban el colegio y la identidad de la BD
y las escrituras se auditan en la misma transacción.

`GET .../courses/{courseKey}/team?on=AAAA-MM-DD` entrega el curso, la fecha,
jefaturas y apoyos vigentes, asignaturas activas, docentes y personal
involucrado. La fecha debe pertenecer al año del curso; por defecto se usa la
fecha de Santiago ajustada a los límites del año. `support_ready` y
`subject_history_ready` indican disponibilidad; si falta el historial no se
presentan asignaturas ni docentes como verificados. La actualización 031 no
reconstruye transiciones anteriores. En presencia de reemplazo se incluyen
titular y reemplazante con su `role_label`; el consumidor prioriza al último.

`PUT .../courses/{courseKey}/homeroom` recibe `staff_key` (ULID o `null`) y
`effective_from` (AAAA-MM-DD). Registra o termina una jefatura conservando el
historial; un reenvío equivalente es idempotente. La fecha respeta el año y
sus límites, se rechazan asignaciones futuras o superpuestas y se exige un
funcionario activo del colegio. Cada cambio se audita transaccionalmente.
La gestión de reemplazos de jefatura sigue pendiente. Una jefatura o asignación
PIE vigente puede habilitar la consulta limitada de apoyo educativo descrita
más abajo si cumple los demás requisitos; no concede acceso general a salud.

### Horarios de clases: API local

Todas las rutas tienen el prefijo `/schools/{school}/academic-organization`,
requieren administrador escolar activo y plugin habilitado, comprueban la
identidad de Gestión y restringen cursos y asignaturas al establecimiento.
Las escrituras y su auditoría comparten transacción.

- `GET /courses/{courseKey}/schedule`: curso, plantillas, bloques, asignaciones
  de plantilla, versiones, actividades y participantes correspondientes.
  Si faltan tablas de 009 devuelve `ready: false`.
- `POST /schedule-templates`: recibe `academic_year_key`, `name` y `blocks`;
  cada bloque incluye `weekday` ISO 1–7, `name`, `block_type` (`class`,
  `break`, `meal`, `other`), `starts_at` y `ends_at` en HH:MM. Rechaza
  intervalos inválidos y superpuestos; las plantillas son inmutables.
- `POST /courses/{courseKey}/schedule-drafts`: recibe `name` y crea borrador
  individual con revisión 1. No exige docentes.
- `POST /courses/{courseKey}/schedules/{versionKey}/copy`: recibe `name` y
  `revision`, y copia un horario individual a un borrador. Rechaza actividades
  compartidas o con funcionarios, para evitar omitir asociaciones.
- `POST /courses/{courseKey}/schedule-drafts/{versionKey}/activities`: recibe
  `revision`, `subject_key`, `weekday`, `starts_at`, `ends_at`. La asignatura
  debe estar activa y habilitada para el curso. `PUT` a la misma ruta con
  `/{activityKey}` modifica y `DELETE` con `revision` retira una clase.
- `POST /courses/{courseKey}/schedule-drafts/{versionKey}/swap`: intercambia
  atómicamente las ubicaciones de `first` y `second` con `revision`.
- `POST /courses/{courseKey}/schedule-drafts/{versionKey}/publish`: recibe
  `revision`, `schedule_template_key`, `effective_from` y `effective_until`
  opcional. Requiere actividades dentro de bloques lectivos, asignaturas
  habilitadas y ausencia de cruces del curso, funcionarios y vigencias.
- `POST /courses/{courseKey}/schedules/{versionKey}/end`: acorta una vigencia
  publicada sin modificar el pasado; recibe `revision` y `effective_until`.
  Mantiene la vigencia de plantilla en sincronía.

Las ediciones comparan la revisión bajo bloqueo; una revisión caducada devuelve
409. No se modifican clases compartidas ni con funcionarios. La API aún no
permite asignar funcionarios a clases, modelar grupos, sustituciones, horarios
alternados ni editar una plantilla: crear otra plantilla es la alternativa.
El editor local utiliza estas rutas; su recorrido real en navegador y la
validación en MariaDB y concurrencia con múltiples procesos están pendientes.
Las pruebas actuales del backend usan SQLite.

## Importación parcial de matrícula

Las rutas `POST /api/v1/catalog/schools/{school}/enrollment/import/preview` y `POST /api/v1/catalog/schools/{school}/enrollment/import` aceptan el campo opcional `source_system`: hasta 40 caracteres ASCII, minúsculas, números, guion o guion bajo, comenzando por letra o número. Sin él se conserva el origen `mateo_laravel` para compatibilidad. La revisión y la escritura detectan duplicados por origen, identificador de fuente y año escolar. Cambiar la fuente exige volver a revisar el lote.

La revisión y confirmación aceptan `default_enrolled_on` opcional (`AAAA-MM-DD`), usado únicamente si una fila carece de `enrolled_on`. La respuesta de revisión informa la fecha y procedencia por fila y los conteos `source_date_count` y `common_date_count`. La escritura requiere la migración Gestión 013 y conserva la procedencia; los registros anteriores quedan con origen desconocido.

Cada fila de importación puede incluir `address_line`, `country_code`, `commune_code` y `region_code`. Si se informa domicilio, debe incluir país explícito; no se admite ubicación sin domicilio. Se valida la forma de los códigos, no su correspondencia con catálogos oficiales. El domicilio se registra con la persona dentro de la transacción.

La creación de una persona o estudiante acepta opcionalmente `address` con `line`, `commune_code` y `region_code`; el domicilio chileno se guarda junto con la persona en la misma transacción. Correo y teléfono siguen siendo opcionales.

`POST /api/v1/catalog/schools/{school}/enrollment/students/{studentKey}/guardians/new-person` crea la persona y su vínculo con el estudiante en una sola transacción. Requiere identidad, fecha de vigencia y las tres funciones de contacto explícitas; valida duplicados y contacto principal bajo bloqueo. Usa la misma autorización y verificación de instalación escolar que el resto de matrícula.

`POST /api/v1/catalog/schools/{school}/enrollment/register` registra en una transacción al nuevo estudiante y su matrícula, previa validación de identidad, curso, cupo, fecha de formalización y permisos. La transacción crea también domicilio opcional, periodos, estado y auditoría. No fusiona personas existentes ni registra contactos en el mismo paso.

`POST /api/v1/catalog/schools/{school}/enrollment/documents/course-list` recibe `academic_year_key` y `course_key`, comprueba la pertenencia del curso al año y devuelve todas las matrículas activas o registradas del curso, ordenadas por apellidos y nombre. Exige la autorización y verificación de instalación de matrícula y registra la preparación en auditoría. El navegador prepara una lista imprimible; no es el libro oficial de matrícula ni una exportación EDE.

El listado paginado `GET /schools/{school}/enrollment/records` incluye el tipo y número de documento y, si existe el perfil de matrícula, el sexo declarado. Solo se entrega tras las comprobaciones de acceso y aislamiento del módulo. El cliente combina las páginas de un curso y rechaza cambios detectados durante la carga; estas comprobaciones no constituyen una instantánea transaccional completa.

La preparación local de salud agrega `POST .../records/{enrollmentKey}/health/read` y `POST .../records/{enrollmentKey}/health`, ambos sin caché. Requieren colegio habilitado específicamente por configuración, matrícula habilitada y membresía activa como administrador o directivo. La lectura devuelve `reviewed_for_academic_year`; solo guardar marca la información actual como revisada para el año de la matrícula. La lectura y escritura se auditan transaccionalmente; la escritura cifra con una clave versionada. Las correcciones del mismo día conservan el cifrado anterior en `gestion_health_record_revisions`, que requiere la migración Gestión 016. La captura no debe activarse hasta completar las pruebas y la evaluación de licitud.

`POST .../records/{enrollmentKey}/pie-support/read` ofrece una proyección limitada a necesidades de apoyo declaradas, apoyos informados y participación en PIE informada, junto con `reviewed_for_academic_year`. Exige habilitación de salud por colegio, membresía activa docente o asistente profesional, módulo activo y una asignación vigente de jefatura o como docente o profesional PIE al curso de una matrícula vigente, asociada a un funcionario activo del mismo colegio. La lectura se audita, no devuelve alergias, medicamentos ni seguros y no genera diagnósticos ni incorporación al programa. La interfaz de consulta de estos roles aún no está implementada.

`POST .../records/{enrollmentKey}/declarations/read` y `POST .../records/{enrollmentKey}/declarations` guardan por matrícula declaraciones informadas sobre uso de imágenes, opción de religión, constancia documental y restricciones judiciales. Están deshabilitadas por defecto; requieren habilitación por colegio y membresía activa de administrador o directivo. El contenido se cifra y audita separadamente de salud y se conservan versiones, sin respuestas predeterminadas. Registrar una opción no prueba por sí solo consentimiento ni reemplaza el respaldo documental; evaluar la licitud y alcance de cada campo antes de habilitarlo.

El registro y la edición de estudiante admiten `profile` con `declared_sex`, `declared_nationality`, `declared_commune`, `previous_school`, `lives_with`, `sibling_count`, `siblings_courses` e `is_new_student`. La edición exige `enrollment_key` perteneciente al estudiante y guarda persona, dirección y perfil en una misma transacción. El detalle y documento de ficha devuelven el perfil; el certificado de alumno regular no lo incluye. Se requiere Gestión 014 para guardar un perfil.

Las operaciones de creación, vinculación y cambio de apoderado aceptan un `profile` opcional con `declared_nationality`, `address_line`, `education_level`, `occupation` y `work_schedule`. Los valores se conservan por período de vínculo en Gestión 015; al crear el período siguiente se copia el perfil anterior si no se envió uno nuevo. La importación admite el mismo objeto anidado en cada contacto validado. El detalle y ficha devuelven el perfil; el certificado regular lo excluye.

La lectura de matrícula incluye `primary_guardians` por año cuando existen las tablas de vínculos y apoderados: cuenta personas distintas con vínculo principal vigente a la fecha de consulta y al menos un estudiante activo de ese año. No incluye suplentes ni vínculos vencidos; el conteo de años anteriores refleja vínculos vigentes al consultar, no una reconstrucción histórica. Si las tablas no están disponibles se omite el campo. La retención no se calcula aún.

El resumen por año incluye además `guardians_mother`, `guardians_father`, `guardians_other` y `guardians_unknown`: cada persona con vínculo principal vigente aparece una sola vez; parentescos vacíos o contradictorios se agrupan como desconocidos. El agregado es por colegio y solo se devuelve al usuario autorizado.

El resumen anual ofrece `guardian_education_*` cuando existen perfiles de contacto: agrupa por persona y nivel educativo de vínculos principales vigentes para estudiantes matriculados. Datos faltantes, no reconocidos o contradictorios se cuentan como desconocidos; solo se entrega el agregado al usuario autorizado. Los vínculos se evalúan al consultar y no reconstruyen la escolaridad histórica.
