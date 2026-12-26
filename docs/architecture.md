# Arquitectura objetivo

**Estado:** el Catálogo y la bóveda cifrada están publicados para pruebas en
`api.mateoapp.cl`. El backend puede resolver y verificar de forma privada una
BD Gestión o LCD previamente autorizada, pero aún falta probarlo contra las BD
reales; la operación académica, la sincronización entre bases y el frontend
Kotlin tampoco están implementados.

```text
Android Kotlin ─┐
                ├──► MateoApp (Laravel API + web Kotlin)
Navegador ──────┘              │
                               ├── BD Plataforma / Catálogo
                               │   colegios, usuarios, roles, conexiones y auditoría
                               ├── Colegio A: BD Gestión + BD LCD
                               └── Colegio B: BD Gestión + BD LCD
```

## Responsabilidades

La BD Plataforma identifica colegios y usuarios, registra pertenencia y roles, conserva un catálogo interno de plugins con dependencias y localiza en privado las bases de cada colegio. No almacena calificaciones, asistencia ni clases. La BD Gestión contiene funciones administrativas y operativas, incluido el reloj control. La BD LCD alojará los registros académicos y su trazabilidad conforme se concrete y valide su modelo. Son responsabilidades lógicas separadas, aunque una sola aplicación Laravel las coordine.

El cliente Kotlin solo recibe datos públicos del catálogo y utiliza la API. No recibe nombres de BD ni credenciales. Laravel valida primero la identidad, el estado del colegio y la autorización del usuario; luego selecciona la conexión correspondiente. El código de colegio enviado por el cliente sirve para identificar la solicitud, **no** constituye autorización. Archivos, cachés, colas, exportaciones y trabajos programados también deben conservar el contexto escolar.

El administrador de plataforma podrá diagnosticar datos escolares mediante sesiones de soporte temporales y auditadas. Por ahora el Catálogo solo **registra** sesiones de consulta; no permite explorar ni modificar datos escolares. El backend sí puede abrir temporalmente una conexión configurada de forma privada para verificar su estructura al provisionar una BD. Su identidad original se conserva en el registro de auditoría.

## Transición desde sistemas existentes

MateoApp no depende de Directibot ni de la instalación original de Mateo. Ambos continúan operando aparte. Cuando se necesite una función existente, se copiará y adaptará dentro de este repositorio. Los colegios nuevos parten vacíos; la eventual migración del colegio piloto será un proyecto posterior con conciliación y respaldo propios.

## Backend del Catálogo

El backend en [`../backend/`](../backend/) usa Laravel 13. `catalog:verify` confirma el nombre exacto de la BD configurada y consulta su estructura y la restricción `002` sin escribir. Una migración de línea base registra el esquema SQL importado en el historial de Laravel sin recrear sus tablas y exige una segunda comprobación del nombre de la BD. `catalog:bootstrap-admin` crea una sola vez el primer superadministrador con contraseña oculta y auditada. La [API administrativa versionada](catalog-api.md) administra identidades, colegios, membresías, módulos, referencias de BD y auditoría con sesión y autorización.

Las conexiones escolares no se reciben desde Kotlin. El Catálogo conserva por cada BD una configuración cifrada con `APP_KEY` en una tabla separada; ningún endpoint devuelve host, usuario, contraseña ni el identificador interno de conexión. Al verificar una BD, Laravel descifra la configuración solo en memoria, crea una conexión de ejecución con un nombre interno por colegio y propósito, comprueba la lista de tablas y su versión de esquema, y la purga al concluir. El mismo patrón será obligatorio para futuras operaciones de Gestión/LCD. La verificación actual es de solo lectura y no implementa aún las reglas académicas ni las escrituras escolares.

## Plugins internos

El Catálogo central registra plugins internos en `platform_modules`, las dependencias en `platform_module_dependencies` y la instalación por colegio en `school_modules`. La superadministración es la única capaz de consultar o cambiar este estado. Ninguna solicitud del cliente puede inventar una clave de plugin: Laravel exige una definición registrada, valida su estado y dependencias, y escribe un evento específico junto con la auditoría general.

Todos los módulos del proyecto Mateo original son candidatos a convertirse en plugins, pero se portarán de manera gradual y contra los datos de Gestión o LCD que les correspondan. En la primera etapa no se ejecuta código de terceros, no se permite una desinstalación destructiva y no se habilita un plugin `planned`. Documentos será el primer vertical funcional; hasta que exista no se modifica Gestión ni LCD ni se declara disponibilidad escolar.

Los perfiles de avatar también son datos centrales por persona, no por colegio.
`user_avatar_profiles` almacena la elección entre el preset `mateo` y una
referencia a un asset privado propio de `user_console_assets`. Laravel resuelve
la persona desde la sesión de plataforma, verifica propiedad y finalidad del
asset, y nunca entrega una URL pública, bytes de imagen ni un identificador
escolar. Una selección heredada que ya no sea válida se normaliza al preset.
Gestión y LCD no almacenan ni consultan avatares.

## Estado de las bases escolares

El dump del colegio piloto fue inventariado como referencia de portabilidad. No
se usará como plantilla de una instalación nueva: contiene 213 tablas de
responsabilidades mezcladas, incluidas operaciones de reloj control y tablas de
respaldo. Se diseñaron esquemas v1 vacíos y ya se importaron en dos BD nuevas
sin datos; requieren reinicio controlado a su versión vigente, prueba aislada
de motor y posterior implementación Laravel.
La decisión adoptada y sus consecuencias están en
`decisions/0005-base-limpia-gestion-lcd.md`.
Los límites funcionales iniciales de cada base están documentados en
`../database/gestion/README.md` y
`../database/lcd/README.md`.

## Pendiente de diseño o validación

- Contratos de API pública y autenticación de Kotlin/Android.
- Prueba de alta segura de BD escolares cifradas contra MariaDB de Hostinger.
- Prueba aislada de los esquemas SQL v1 de Gestión y LCD, sincronización outbox y fuente única de escritura para hechos académicos.
- Procedimiento de alta automática o manual de nuevas bases por colegio.
- Estrategia de archivos, trabajos programados, respaldo y restauración por colegio.
- Validación funcional y normativa del LCD/EDE; la separación de bases no acredita cumplimiento.
