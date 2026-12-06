# UparAula — Backend (Laravel 11 + PHP 8.5)

App de gestión escolar para docentes de Colombia. El frontend vive en otro
repositorio: `FrontUparAula` (React 18 + Vite + TypeScript). La especificación
original está en `PROMPT_UPARAULA_1.md`, en la carpeta padre del proyecto.

El historial detallado del proyecto (fases, bugs reales y sus causas, decisiones
tomadas con el usuario) está en `docs/contexto-claude.md`. Vale la pena leerlo
antes de tocar el motor de notas, la asistencia o los monitores.

## Comandos

```bash
php artisan serve                 # API en http://localhost:8000
php artisan test                  # 165 pruebas (SQLite en memoria, no toca MySQL)
php artisan migrate               # nunca migrate:fresh sin permiso explícito
php artisan queue:work            # solo para Web Push; los reportes ya no usan la cola
```

MySQL local: base `uparaula` en `127.0.0.1:3306`. Se cae seguido; si no responde,
pídele al usuario que la inicie en vez de adivinar comandos.

## Estructura

- **Notas**: `GradeCalculatorService` calcula columnas (`manual`, `from_attendance`,
  `from_participation`, `custom_formula`), definitivas de sección y de período.
  `GradeObserver`/`AttendanceObserver` disparan el recálculo solo.
- **Convenciones** (`grade_conventions`, por docente): NP, ✓… con nota opcional.
  `grades.convention_id` + `score` = valor de la convención (null = no cuenta en el
  promedio). La planilla usa las del docente del curso; cambiar el valor de una
  convención reescribe las notas que la usan y recalcula.
- **Escala de valoración** (`performance_levels`, por institución): niveles con
  rango, equivalencia nacional (bajo/basico/alto/superior, Decreto 1290 de 2009
  art. 5) y color. `PerformanceScale` (servicio) da la escala sugerida, el nivel de
  una nota y el color aclarado para Excel/PDF. `min_passing_grade` se deriva de la
  escala (inicio del primer nivel que no es Bajo) y solo cambia por
  `PUT /institutions/{id}/performance-levels`.
- **Dirección de grupo**: `groups.director_id`. `Group::canBeOverseenBy` (admin o
  director) abre el consolidado, los boletines y la prematrícula;
  `Group::studentsCanBeManagedBy` (admin, o docentes del grupo si
  `institutions.teachers_manage_students`) abre matrícula, retiro y traslado.
  `GroupOverviewService` arma el consolidado y los datos del boletín. Las
  descargas de `GroupDirectorController` son directas (sin cola).
- **Estructura académica**: `grade_levels` (grados), `shifts` (jornadas),
  `class_blocks` (bloques y descansos por jornada). Los grupos apuntan a un grado
  y una jornada; las materias se vinculan a grados (`grade_level_subject`).
- **Grupos de trabajo** (`work_groups`, `work_group_members`, por actividad manual):
  `PUT /grade-columns/{id}/work-groups` guarda todos juntos. La nota del grupo se
  copia a `grades` de cada integrante; solo se reescribe a todos si cambió, si no,
  solo a los nuevos (se respeta la nota cambiada a mano). El motor no sabe de grupos.
- **Monitores**: `course_monitors`, `monitor_submissions` (propuesta pendiente) y
  `participations`. Nada del monitor toca los datos reales hasta que el docente
  aprueba, y eso pasa por `MonitorReviewService`.
- **Autorización**: `GroupSubjectPolicy` para todo lo del aula, `InstitutionPolicy`
  (`manageAcademics`) para lo institucional. Los monitores quedan fuera de toda la
  API del docente por el middleware `not.monitor`.

## Trampas conocidas (todas costaron un bug real)

- **PHP 8.5**: `public/index.php` y `artisan` llevan `error_reporting(E_ALL & ~E_DEPRECATED)`.
  Sin eso, un aviso de deprecación se imprime antes de los headers y rompe CORS/JSON.
- **Fechas**: nunca compares una columna con cast `date` usando `where()` contra un
  string. Usa `whereDate()`. Tampoco uses `updateOrCreate()` con esas columnas.
- **Relaciones que pisan columnas**: si el modelo tiene columna `x` y relación que
  serializa como `x`, cargarla la reemplaza en el JSON. Pasó con
  `BehaviorAnnotation::registeredBy` y con `Group::gradeLevel` (columna `grade_level`).
  Revisa el nombre serializado antes de hacer `->with()` para una respuesta.
- **Enums**: cambiarlos necesita SQL crudo en MySQL y `->change()` en SQLite
  (no hay `doctrine/dbal`). Mira las migraciones de `document_type` y `column_type`.
- **Fixtures**: crear `SectionFinal`/`PeriodFinal` a mano choca con los observers.
  Deja que la cascada los cree.
- **Validación de archivos**: usa `mimetypes`, no `mimes`, o `UploadedFile::fake()`
  falla siempre. Los Excel que se importan no van por `mimetypes`: pasan por
  `SpreadsheetUpload::load()`, que revisa los bytes (solo .xlsx real, sin macros, sin
  bomba ZIP) y usa el lector de Xlsx. `IOFactory::load` adivina el formato y abría un
  CSV o un HTML renombrado.
- `Homework` necesita `$table` explícito: el pluralizador lo trata como incontable.

## Producción

Backend en `https://uparaulaback.upartechnology.com`. Despliegue: subir código,
respaldar la base y `php artisan migrate --force` (nunca `fresh`/`refresh`).
`FRONTEND_URL` del `.env` controla CORS. `SANCTUM_STATEFUL_DOMAINS` no se usa:
la autenticación es por token, `statefulApi()` nunca se registra.

## Pendiente

El plan de trabajo único (lo que la base guarda y la app no deja crear ni editar)
está en `FrontUparAula/CLAUDE.md`. Fases 1 a 4 hechas; queda la Fase 5 (decisiones
pendientes con el usuario).
