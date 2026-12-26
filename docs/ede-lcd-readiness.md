# Preparación EDE y Libro de Clases Digital

**Estado:** preparación arquitectónica; sin certificación ni declaración de
cumplimiento.  
**Última revisión de fuentes públicas:** 2026-10-22.

## Qué exige la preparación

La documentación pública de EDE describe un proceso técnico que incluye el
mapeo del modelo al CEDS, archivos de mapeo, scripts de validación y un
contenedor de producción local. MateoApp debe recorrer y evidenciar ese proceso
para la versión vigente antes de que un colegio adopte LCD como registro
oficial. Fuente: [desarrolladores LCD de
EDE](https://www.ede.mineduc.cl/desarrolladores/libro-de-clases-digital).

La revisión de fuentes oficiales del 2026-10-22 consideró además el [portal
para desarrolladores](https://www.ede.mineduc.cl/desarrolladores), el [mapeo
público LCD/EDE](https://docs.google.com/spreadsheets/d/1W5JNVZmO2_kYjvSU8zRQF-lMBCxDdvxguVobTQ0Jd-w/edit), el
[contenedor de validación](https://www.ede.mineduc.cl/desarrolladores/contenedor),
la [validación transaccional de firma](https://www.ede.mineduc.cl/desarrolladores/validaci%C3%B3n-transaccional)
y la [validación masiva](https://www.ede.mineduc.cl/desarrolladores/validaci%C3%B3n-masiva).
Los enlaces se revisarán antes de cada liberación: EDE puede actualizar sus
artefactos sin cambiar la arquitectura interna de MateoApp.

La información mínima publicada para el libro incluye antecedentes generales
del estudiante, control de asignatura, control de asistencia, evaluaciones,
anotaciones de convivencia y atenciones de profesionales/aula común/PIE. El
sitio también requiere que las acciones sobre datos queden registradas, que la
información sea exportable y que exista respaldo de al menos cinco años. La
circular aplicable prevalece si contradice material explicativo. Fuente:
[Preguntas frecuentes EDE](https://www.ede.mineduc.cl/faq).

Además, cada software debe disponer de una sección que descargue la información
del libro para el destinatario Mineduc (EDE), a fin de enviar el archivo a su
revisión y obtener un reporte. Fuente: [verificación de
sistemas](https://www.ede.mineduc.cl/usuarios/verifique-si-su-sistema-cumple-con-el-est%C3%A1ndar-de-datos-para-la-educaci%C3%B3n).

## Hitos de MateoApp

| Hito | Evidencia requerida | Estado |
| --- | --- | --- |
| Separación de responsabilidades Gestión/LCD | decisión arquitectónica e inventario del legado | Hecho a nivel de diseño; no es cumplimiento. |
| Modelo LCD v1.2 | esquema único, reiniciable, con proyecciones, revisiones, auditoría, cobertura estructural EDE y control de versión | Preparado para reinicio controlado: 45 tablas LCD. La importación anterior de 44 fue confirmada por el propietario. No es certificación. |
| Mapeo CEDS/EDE | matriz campo a campo contra la versión técnica vigente | Pendiente. |
| Exportación EDE | archivo por colegio, periodo y destinatario; sin mezclar colegios | Pendiente. |
| Validación oficial | resultado archivado del validador/reporte EDE | Pendiente. |
| Firma y control de identidad | integración y pruebas del mecanismo vigente, con 2FA cuando aplique | Pendiente. |
| Datos duales y de salud | estructura condicional dual y datos sensibles cifrados dentro del esquema único | Diseñado; sin backend de cifrado, autorización ni respaldo todavía. |
| Respaldo y recuperación | ensayo documentado de retención, restauración y trazabilidad | Pendiente para las BD escolares. |
| Piloto controlado | autorización del sostenedor, capacitación y conciliación de registros | Pendiente. |

Las brechas de datos identificadas al contrastar el esquema v1 con el mapeo
público están en `data/brechas-ede-lcd-v1.md`.
El catálogo de tablas no se toma como certificación: se corregirá mediante
migraciones aditivas y una matriz campo-a-campo antes de activar la operación
oficial.

## Regla de operación durante la transición

Un colegio puede preparar la infraestructura LCD mientras continúa con su libro
actual. Mientras no exista adopción formal y validación de los requisitos
vigentes, los datos de LCD son de prueba o preparación y no sustituyen el
registro oficial. Al optar por el formato digital para fiscalización, se debe
definir un único formato oficial; el material público de EDE señala que no se
deben usar ambos para ese fin.

## Control de cambios

Antes de cada año escolar y antes de liberar una exportación, se revisarán las
fuentes oficiales y la circular vigente. Se registrará la versión de los
artefactos EDE utilizados, su fecha, el resultado de validación y cualquier
brecha. Nunca se concluirá cumplimiento basándose solo en tablas SQL.
