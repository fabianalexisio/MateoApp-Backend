<?php

namespace App\Http\Controllers\Api\V1\Catalog;

use App\CatalogAudit;
use App\Http\Controllers\Controller;
use App\Models\School;
use App\Models\User;
use App\PlatformModuleRegistry;
use App\SchoolDatabaseConfiguration;
use App\SchoolDatabaseVerifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Throwable;

class SchoolConfigurationController extends Controller
{
    public function show(School $school, PlatformModuleRegistry $registry): JsonResponse
    {
        $databases = DB::table('school_databases')
            ->where('school_id', $school->id)
            ->select(['purpose', 'status', 'schema_version', 'last_verified_at'])
            ->orderBy('purpose')
            ->get();
        $modules = DB::table('school_modules as installations')
            ->leftJoin('platform_modules as modules', 'modules.id', '=', 'installations.platform_module_id')
            ->where('installations.school_id', $school->id)
            ->select([
                'installations.module_key', 'installations.is_enabled', 'installations.status',
                'installations.installed_version', 'installations.enabled_at',
                'modules.name', 'modules.category', 'modules.current_version', 'modules.status as catalog_status',
            ])
            ->orderBy('installations.module_key')
            ->get();

        return response()->json([
            'data' => [
                'databases' => $databases,
                'modules' => $modules,
                'available_modules' => $registry->all()->values(),
            ],
        ]);
    }

    public function database(Request $request, School $school, string $purpose, SchoolDatabaseConfiguration $configuration): JsonResponse
    {
        if (! in_array($purpose, ['gestion', 'lcd'], true)) {
            return response()->json(['message' => 'Propósito de BD desconocido.'], 404);
        }

        $data = $request->validate([
            'database_name' => ['required', 'string', 'max:120', 'regex:/^[a-z0-9_]+$/'],
        ]);

        try {
            DB::transaction(function () use ($configuration, $school, $purpose, $data, $request): void {
                DB::table('schools')->where('id', $school->id)->lockForUpdate()->first();
                $configuration->configure($school, $purpose, $data['database_name'], $request->user(), $request->ip());
            });
        } catch (\InvalidArgumentException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        return response()->json(['data' => ['purpose' => $purpose, 'status' => 'pending']]);
    }

    public function credentials(Request $request, School $school, string $purpose, SchoolDatabaseConfiguration $configuration): JsonResponse
    {
        if (! in_array($purpose, ['gestion', 'lcd'], true)) {
            return response()->json(['message' => 'Propósito de BD desconocido.'], 404);
        }

        $data = $request->validate([
            'driver' => ['required', 'string', Rule::in(config('school-databases.allowed_drivers', []))],
            'host' => ['required', 'string', Rule::in(config('school-databases.allowed_hosts', []))],
            'port' => ['required', 'integer', 'between:1,65535'],
            'username' => ['required', 'string', 'max:191'],
            'password' => ['required', 'string', 'max:255'],
        ]);

        try {
            DB::transaction(function () use ($configuration, $school, $purpose, $data, $request): void {
                DB::table('schools')->where('id', $school->id)->lockForUpdate()->first();
                $data['port'] = (int) $data['port'];
                $configuration->storeCredentials($school, $purpose, $data, $request->user(), $request->ip());
            });
        } catch (\RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        return response()->json(['data' => ['purpose' => $purpose, 'status' => 'pending']]);
    }

    public function connection(Request $request, School $school, string $purpose, SchoolDatabaseConfiguration $configuration): JsonResponse
    {
        if (! in_array($purpose, ['gestion', 'lcd'], true)) {
            return response()->json(['message' => 'Propósito de BD desconocido.'], 404);
        }

        $data = $request->validate([
            'database_name' => ['required', 'string', 'max:120', 'regex:/^[a-z0-9_]+$/'],
            'driver' => ['required', 'string', Rule::in(config('school-databases.allowed_drivers', []))],
            'host' => ['required', 'string', Rule::in(config('school-databases.allowed_hosts', []))],
            'port' => ['required', 'integer', 'between:1,65535'],
            'username' => ['required', 'string', 'max:191'],
            'password' => ['required', 'string', 'max:255'],
        ]);

        try {
            DB::transaction(function () use ($configuration, $school, $purpose, $data, $request): void {
                DB::table('schools')->where('id', $school->id)->lockForUpdate()->first();
                $configuration->configure($school, $purpose, $data['database_name'], $request->user(), $request->ip());
                $configuration->storeCredentials($school, $purpose, [
                    'driver' => $data['driver'], 'host' => $data['host'], 'port' => (int) $data['port'],
                    'username' => $data['username'], 'password' => $data['password'],
                ], $request->user(), $request->ip());
            });
        } catch (\InvalidArgumentException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        return response()->json(['data' => ['purpose' => $purpose, 'status' => 'pending']]);
    }

    public function verifyDatabase(Request $request, School $school, string $purpose, SchoolDatabaseConfiguration $configuration, SchoolDatabaseVerifier $verifier): JsonResponse
    {
        if (! in_array($purpose, ['gestion', 'lcd'], true)) {
            return response()->json(['message' => 'Propósito de BD desconocido.'], 404);
        }

        $schemaVersion = DB::transaction(function () use ($school, $purpose, $configuration, $verifier, $request): ?string {
            DB::table('schools')->where('id', $school->id)->lockForUpdate()->first();
            try {
                $version = $verifier->verify($school, $purpose);
                $configuration->markVerified($school, $purpose, $version, $request->user(), $request->ip());

                return $version;
            } catch (Throwable $exception) {
                DB::table('school_databases')->where('school_id', $school->id)->where('purpose', $purpose)->update([
                    'status' => 'pending', 'schema_version' => null, 'last_verified_at' => null, 'updated_at' => now(),
                ]);

                return null;
            }
        });
        if ($schemaVersion === null) {
            return response()->json(['message' => 'No se pudo verificar la BD escolar.'], 422);
        }

        return response()->json(['data' => ['purpose' => $purpose, 'status' => 'ready', 'schema_version' => $schemaVersion]]);
    }

    public function module(Request $request, School $school, string $moduleKey, CatalogAudit $audit, PlatformModuleRegistry $registry): JsonResponse
    {
        $module = $registry->find($moduleKey);

        if ($module === null) {
            return response()->json(['message' => 'Plugin no registrado en el Catálogo.'], 404);
        }

        $data = $request->validate([
            'is_enabled' => ['required', 'boolean'],
            'configuration' => ['sometimes', 'array'],
        ]);
        $enabled = (bool) $data['is_enabled'];

        if ($enabled && ! $registry->isInstallable($module)) {
            return response()->json(['message' => 'El plugin aún no está disponible para instalar.'], 409);
        }

        try {
            $configuration = $registry->validateConfiguration($module, $data['configuration'] ?? []);
        } catch (\InvalidArgumentException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        $result = DB::transaction(function () use ($school, $module, $moduleKey, $enabled, $configuration, $data, $audit, $request, $registry): array {
            $installation = DB::table('school_modules')
                ->where('school_id', $school->id)
                ->where('module_key', $moduleKey)
                ->lockForUpdate()
                ->first();

            if ($enabled) {
                $missingDependencies = $registry->missingDependencies($school->id, $module->id);

                if ($missingDependencies !== []) {
                    return ['error' => 'Faltan plugins requeridos: '.implode(', ', array_map(fn (object $dependency): string => $dependency->module_key, $missingDependencies)).'.'];
                }
            } elseif ($installation !== null) {
                $enabledDependents = $registry->enabledDependents($school->id, $module->id);

                if ($enabledDependents !== []) {
                    return ['error' => 'No puede desactivar este plugin mientras estén activos: '.implode(', ', array_map(fn (object $dependent): string => $dependent->module_key, $enabledDependents)).'.'];
                }
            } else {
                return [
                    'module_key' => $moduleKey,
                    'is_enabled' => false,
                    'status' => 'not_installed',
                    'installed_version' => null,
                ];
            }

            $now = now();
            $previouslyEnabled = $installation !== null && (bool) $installation->is_enabled;
            $previousConfiguration = $installation === null ? [] : $this->decodeConfiguration($installation->configuration);
            $nextConfiguration = array_key_exists('configuration', $data) ? $configuration : $previousConfiguration;
            $eventAction = $installation === null ? 'installed' : null;

            if ($installation === null) {
                DB::table('school_modules')->insert([
                    'school_id' => $school->id,
                    'module_key' => $moduleKey,
                    'platform_module_id' => $module->id,
                    'is_enabled' => $enabled,
                    'status' => $enabled ? 'enabled' : 'disabled',
                    'installed_version' => $module->current_version,
                    'configuration' => json_encode($nextConfiguration, JSON_THROW_ON_ERROR),
                    'installed_by_user_id' => $request->user()->id,
                    'installed_at' => $now,
                    'enabled_at' => $enabled ? $now : null,
                    'enabled_by_user_id' => $enabled ? $request->user()->id : null,
                    'disabled_at' => $enabled ? null : $now,
                    'disabled_by_user_id' => $enabled ? null : $request->user()->id,
                    'updated_at' => $now,
                ]);
            } else {
                $changes = [
                    'platform_module_id' => $module->id,
                    'is_enabled' => $enabled,
                    'status' => $enabled ? 'enabled' : 'disabled',
                    'installed_version' => $module->current_version,
                    'configuration' => json_encode($nextConfiguration, JSON_THROW_ON_ERROR),
                    'updated_at' => $now,
                ];

                if ($enabled && ! $previouslyEnabled) {
                    $changes['enabled_at'] = $now;
                    $changes['enabled_by_user_id'] = $request->user()->id;
                    $changes['disabled_at'] = null;
                    $changes['disabled_by_user_id'] = null;
                    $eventAction = 'enabled';
                }

                if (! $enabled && $previouslyEnabled) {
                    $changes['disabled_at'] = $now;
                    $changes['disabled_by_user_id'] = $request->user()->id;
                    $eventAction = 'disabled';
                }

                if ($eventAction === null && $nextConfiguration !== $previousConfiguration) {
                    $eventAction = 'configured';
                }

                DB::table('school_modules')
                    ->where('school_id', $school->id)
                    ->where('module_key', $moduleKey)
                    ->update($changes);
            }

            if ($eventAction !== null) {
                DB::table('module_installation_events')->insert([
                    'school_id' => $school->id,
                    'platform_module_id' => $module->id,
                    'actor_user_id' => $request->user()->id,
                    'action' => $eventAction,
                    'previous_version' => $installation?->installed_version,
                    'current_version' => $module->current_version,
                    'metadata' => json_encode(['enabled' => $enabled], JSON_THROW_ON_ERROR),
                    'occurred_at' => $now,
                ]);
                $audit->record('school.plugin_'.$eventAction, $request->user()->id, $school->id, 'platform_module', $moduleKey, ['enabled' => $enabled, 'version' => $module->current_version], ipAddress: $request->ip());
            }

            return [
                'module_key' => $moduleKey,
                'is_enabled' => $enabled,
                'status' => $enabled ? 'enabled' : 'disabled',
                'installed_version' => $module->current_version,
            ];
        });

        if (isset($result['error'])) {
            return response()->json(['message' => $result['error']], 409);
        }

        return response()->json(['data' => $result]);
    }

    public function memberships(School $school): JsonResponse
    {
        $memberships = DB::table('school_memberships')
            ->join('users', 'users.id', '=', 'school_memberships.user_id')
            ->where('school_memberships.school_id', $school->id)
            ->select(['school_memberships.id', 'users.uuid as user_uuid', 'users.name', 'school_memberships.status'])
            ->orderBy('users.name')
            ->paginate(20);

        $roles = DB::table('school_membership_roles')
            ->whereIn('membership_id', $memberships->getCollection()->pluck('id'))
            ->get(['membership_id', 'role_key'])
            ->groupBy('membership_id');

        $memberships->through(function ($membership) use ($roles): array {
            return [
                'user_uuid' => $membership->user_uuid,
                'name' => $membership->name,
                'status' => $membership->status,
                'roles' => ($roles->get($membership->id) ?? collect())->pluck('role_key')->values(),
            ];
        });

        return response()->json($memberships);
    }

    public function membership(Request $request, School $school, User $user, CatalogAudit $audit): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(['invited', 'active', 'suspended', 'revoked'])],
            'roles' => ['required', 'array', 'min:1', 'max:11'],
            'roles.*' => ['required', 'string', 'distinct', Rule::in(['school_admin', 'school_leadership', 'school_management', 'teacher', 'staff', 'asipro', 'guardian', 'student', 'health_records', 'pie_health_records', 'enrollment_declarations'])],
        ]);

        DB::transaction(function () use ($school, $user, $data, $audit, $request): void {
            $membership = DB::table('school_memberships')
                ->where('school_id', $school->id)
                ->where('user_id', $user->id)
                ->first();

            if ($membership === null) {
                $membershipId = DB::table('school_memberships')->insertGetId([
                    'school_id' => $school->id,
                    'user_id' => $user->id,
                    'status' => $data['status'],
                    'joined_at' => $data['status'] === 'active' ? now() : null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            } else {
                $membershipId = $membership->id;
                DB::table('school_memberships')->where('id', $membershipId)->update([
                    'status' => $data['status'],
                    'joined_at' => $membership->joined_at ?? ($data['status'] === 'active' ? now() : null),
                    'updated_at' => now(),
                ]);
                DB::table('school_membership_roles')->where('membership_id', $membershipId)->delete();
            }

            foreach ($data['roles'] as $role) {
                DB::table('school_membership_roles')->insert([
                    'membership_id' => $membershipId,
                    'role_key' => $role,
                    'granted_by_user_id' => $request->user()->id,
                    'granted_at' => now(),
                ]);
            }

            $audit->record('school.membership_changed', $request->user()->id, $school->id, 'user', $user->uuid, ['status' => $data['status'], 'roles' => $data['roles']], ipAddress: $request->ip());
        });

        return response()->json(['data' => ['user_uuid' => $user->uuid, 'status' => $data['status'], 'roles' => $data['roles']]]);
    }

    /** @return array<string, mixed> */
    private function decodeConfiguration(mixed $configuration): array
    {
        if (is_array($configuration)) {
            return $configuration;
        }

        if (! is_string($configuration)) {
            return [];
        }

        $decoded = json_decode($configuration, true);

        return is_array($decoded) && ! array_is_list($decoded) ? $decoded : [];
    }
}
