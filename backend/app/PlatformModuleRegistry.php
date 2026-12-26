<?php

namespace App;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Catálogo interno de capacidades que pueden instalarse por colegio.
 *
 * La BD es la fuente de verdad en ejecución. Las definiciones iniciales solo
 * permiten poblar de forma reproducible una instalación nueva o una prueba.
 */
class PlatformModuleRegistry
{
    /** @var list<string> */
    private const INSTALLABLE_STATUSES = ['available', 'experimental'];

    /**
     * @return list<array{
     *     module_key: string,
     *     name: string,
     *     category: string,
     *     description: string,
     *     current_version: string,
     *     status: string,
     *     required_permissions: list<string>,
     *     configuration_schema: array<string, mixed>
     * }>
     */
    public function initialModules(): array
    {
        return [
            $this->definition('directory', 'Directorio escolar', 'foundation', 'Personas, vínculos y datos mínimos compartidos por otros plugins.', ['school.directory.read', 'school.directory.manage']),
            $this->definition('school-users', 'Usuarios y accesos', 'foundation', 'Vínculos de cuentas, roles y acceso de personas al colegio.', ['school.users.read', 'school.users.manage']),
            $this->definition('academic-organization', 'Organización académica', 'academic', 'Años escolares y cursos del establecimiento.', ['school.academic.read', 'school.academic.manage']),
            $this->definition('enrollment', 'Matrícula', 'academic', 'Procesos de matrícula, cursos y estados de estudiantes.', ['school.enrollment.read', 'school.enrollment.manage']),
            $this->definition('attendance', 'Asistencia', 'academic', 'Registro y consulta de asistencia escolar.', ['school.attendance.read', 'school.attendance.manage']),
            $this->definition('learning', 'Aprendizaje', 'academic', 'Planificación, evaluaciones y reportes pedagógicos.', ['school.learning.read', 'school.learning.manage']),
            $this->definition('documents', 'Documentos', 'academic', 'Documentos internos y escolares con permisos y trazabilidad.', ['school.documents.read', 'school.documents.manage']),
            $this->definition('messaging', 'Mensajes', 'communications', 'Avisos y comunicaciones dirigidas desde el colegio.', ['school.messaging.read', 'school.messaging.manage']),
            $this->definition('wellbeing', 'Bienestar', 'wellbeing', 'Seguimiento y acciones de bienestar con controles reforzados.', ['school.wellbeing.read', 'school.wellbeing.manage']),
            $this->definition('timeclock', 'Reloj control', 'operations', 'Jornada del personal y dispositivos de control horario.', ['school.timeclock.read', 'school.timeclock.manage']),
            $this->definition('school-management', 'Gestión escolar', 'operations', 'Configuración operativa propia de un establecimiento.', ['school.management.read', 'school.management.manage']),
        ];
    }

    /**
     * @return list<array{module_key: string, required_module_key: string, min_version: ?string}>
     */
    public function initialDependencies(): array
    {
        return [
            ['module_key' => 'school-users', 'required_module_key' => 'directory', 'min_version' => null],
            ['module_key' => 'enrollment', 'required_module_key' => 'directory', 'min_version' => null],
            ['module_key' => 'attendance', 'required_module_key' => 'enrollment', 'min_version' => null],
            ['module_key' => 'learning', 'required_module_key' => 'enrollment', 'min_version' => null],
            ['module_key' => 'documents', 'required_module_key' => 'directory', 'min_version' => null],
            ['module_key' => 'messaging', 'required_module_key' => 'directory', 'min_version' => null],
            ['module_key' => 'wellbeing', 'required_module_key' => 'enrollment', 'min_version' => null],
            ['module_key' => 'timeclock', 'required_module_key' => 'directory', 'min_version' => null],
            ['module_key' => 'school-management', 'required_module_key' => 'directory', 'min_version' => null],
        ];
    }

    /**
     * @return Collection<int, object>
     */
    public function all(): Collection
    {
        $modules = DB::table('platform_modules')
            ->select([
                'id', 'module_key', 'name', 'category', 'description', 'current_version', 'status',
                'required_permissions', 'configuration_schema', 'minimum_platform_version',
            ])
            ->orderBy('category')
            ->orderBy('name')
            ->get();

        if ($modules->isEmpty()) {
            return $modules;
        }

        $dependencies = DB::table('platform_module_dependencies as dependencies')
            ->join('platform_modules as required_modules', 'required_modules.id', '=', 'dependencies.required_module_id')
            ->whereIn('dependencies.platform_module_id', $modules->pluck('id'))
            ->orderBy('required_modules.module_key')
            ->get([
                'dependencies.platform_module_id',
                'required_modules.module_key as module_key',
                'dependencies.min_version',
            ])
            ->groupBy('platform_module_id');

        return $modules->map(function (object $module) use ($dependencies): object {
            $module->required_permissions = $this->decodeObjectOrList($module->required_permissions, []);
            $module->configuration_schema = $this->decodeObjectOrList($module->configuration_schema, []);
            $module->dependencies = ($dependencies->get($module->id) ?? collect())
                ->map(fn (object $dependency): array => [
                    'module_key' => $dependency->module_key,
                    'min_version' => $dependency->min_version,
                ])
                ->values()
                ->all();

            return $module;
        });
    }

    public function find(string $moduleKey): ?object
    {
        return $this->all()->firstWhere('module_key', $moduleKey);
    }

    public function isInstallable(object $module): bool
    {
        return in_array($module->status, self::INSTALLABLE_STATUSES, true);
    }

    /**
     * @param  array<string, mixed>  $configuration
     * @return array<string, mixed>
     */
    public function validateConfiguration(object $module, array $configuration): array
    {
        /** @var array<string, mixed> $schema */
        $schema = is_array($module->configuration_schema) ? $module->configuration_schema : [];
        /** @var array<string, mixed> $properties */
        $properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
        $unknownKeys = array_diff(array_keys($configuration), array_keys($properties));

        if ($unknownKeys !== []) {
            throw new InvalidArgumentException('La configuración contiene campos no permitidos para este plugin.');
        }

        foreach ($configuration as $key => $value) {
            $expectedType = $properties[$key]['type'] ?? null;

            if (! $this->hasExpectedType($value, $expectedType)) {
                throw new InvalidArgumentException('La configuración contiene un valor con tipo no permitido.');
            }
        }

        return $configuration;
    }

    /**
     * @return list<object>
     */
    public function missingDependencies(int $schoolId, int $platformModuleId): array
    {
        return DB::table('platform_module_dependencies as dependencies')
            ->join('platform_modules as required_modules', 'required_modules.id', '=', 'dependencies.required_module_id')
            ->leftJoin('school_modules as installations', function ($join) use ($schoolId): void {
                $join->on('installations.platform_module_id', '=', 'required_modules.id')
                    ->where('installations.school_id', '=', $schoolId)
                    ->where('installations.is_enabled', '=', true);
            })
            ->where('dependencies.platform_module_id', $platformModuleId)
            ->whereNull('installations.school_id')
            ->orderBy('required_modules.module_key')
            ->get(['required_modules.module_key', 'dependencies.min_version'])
            ->all();
    }

    /**
     * @return list<object>
     */
    public function enabledDependents(int $schoolId, int $platformModuleId): array
    {
        return DB::table('platform_module_dependencies as dependencies')
            ->join('platform_modules as dependent_modules', 'dependent_modules.id', '=', 'dependencies.platform_module_id')
            ->join('school_modules as installations', function ($join) use ($schoolId): void {
                $join->on('installations.platform_module_id', '=', 'dependent_modules.id')
                    ->where('installations.school_id', '=', $schoolId)
                    ->where('installations.is_enabled', '=', true);
            })
            ->where('dependencies.required_module_id', $platformModuleId)
            ->orderBy('dependent_modules.module_key')
            ->get(['dependent_modules.module_key'])
            ->all();
    }

    /**
     * @param  list<string>  $permissions
     * @return array{
     *     module_key: string,
     *     name: string,
     *     category: string,
     *     description: string,
     *     current_version: string,
     *     status: string,
     *     required_permissions: list<string>,
     *     configuration_schema: array<string, mixed>
     * }
     */
    private function definition(string $moduleKey, string $name, string $category, string $description, array $permissions): array
    {
        return [
            'module_key' => $moduleKey,
            'name' => $name,
            'category' => $category,
            'description' => $description,
            'current_version' => '0.1.0',
            'status' => 'planned',
            'required_permissions' => $permissions,
            'configuration_schema' => [
                'type' => 'object',
                'additionalProperties' => false,
                'properties' => [],
            ],
        ];
    }

    private function hasExpectedType(mixed $value, mixed $expectedType): bool
    {
        return match ($expectedType) {
            'boolean' => is_bool($value),
            'integer' => is_int($value),
            'number' => is_int($value) || is_float($value),
            'string' => is_string($value),
            'array' => is_array($value) && array_is_list($value),
            'object' => is_array($value) && ! array_is_list($value),
            null => false,
            default => false,
        };
    }

    /**
     * @param  array<int|string, mixed>  $default
     * @return array<int|string, mixed>
     */
    private function decodeObjectOrList(mixed $value, array $default): array
    {
        if (is_array($value)) {
            return $value;
        }

        if (! is_string($value)) {
            return $default;
        }

        $decoded = json_decode($value, true);

        return is_array($decoded) ? $decoded : $default;
    }
}
