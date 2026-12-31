<?php

namespace App\Http\Controllers\Api\V1\School;

use App\CatalogAudit;
use App\Enrollment\GuardianSchoolIdentity;
use App\ExternalIdentityLinkService;
use App\ExternalIdentityProviderService;
use App\Http\Controllers\Controller;
use App\Models\School;
use App\Models\User;
use App\Models\UserAuthIdentity;
use App\Models\UserIdentityLinkAttempt;
use App\SchoolDatabaseResolver;
use DomainException;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Throwable;

/** Explicit links between school staff and accounts that already belong to the school. */
class SchoolUsersController extends Controller
{
    private const STAFF_CATEGORIES = [
        'directivos' => ['Director', 'Jefe de Unidad Técnico Pedagógica (Jefe UTP)', 'Inspector General'],
        'coordinacion' => ['Coordinador Académico', 'Coordinador de Ciclo', 'Coordinador de Asignatura', 'Coordinador Extraescolar', 'Coordinador JUNAEB', 'Coordinador Convivencia Educativa', 'Coordinador PIE'],
        'docentes' => ['Docente', 'Docente PIE', 'Educadora de Párvulos'],
        'apoyo' => ['Orientador', 'Psicóloga'],
    ];

    public function memberships(Request $request, School $school, SchoolDatabaseResolver $resolver): JsonResponse
    {
        $this->authorizePlugin($request, $school);
        $filter = $request->validate(['user_uuid' => ['nullable', 'uuid']]);
        $members = DB::table('school_memberships as membership')
            ->join('users as account', 'account.id', '=', 'membership.user_id')
            ->where('membership.school_id', $school->id)
            ->when(! empty($filter['user_uuid']), fn ($query) => $query->where('account.uuid', $filter['user_uuid']))
            ->orderBy('account.name')->orderBy('account.uuid')
            ->paginate(20, ['membership.id', 'account.uuid', 'account.name', 'account.email', 'account.status as account_status', 'membership.status']);
        $roles = DB::table('school_membership_roles')->whereIn('membership_id', $members->getCollection()->pluck('id'))
            ->orderBy('role_key')->get(['membership_id', 'role_key'])->groupBy('membership_id');
        $guardianUuids = $members->getCollection()->filter(fn ($member) => in_array('guardian', ($roles->get($member->id) ?? collect())->pluck('role_key')->all(), true))->pluck('uuid')->all();
        $names = [];
        $ready = DB::table('school_databases')->where('school_id', $school->id)->where('purpose', 'gestion')->where('status', 'ready')->exists();
        if ($guardianUuids !== [] && $ready) {
            $names = $this->inSchool($school, $resolver, function (ConnectionInterface $db) use ($school, $guardianUuids): array {
                $identity = $db->table('gestion_installations')->where('installation_id', 1)->value('school_uuid');
                abort_unless(is_string($identity) && hash_equals($school->uuid, $identity), 403);
                if (! $db->getSchemaBuilder()->hasTable('gestion_guardian_account_links')) {
                    return [];
                }

                return (new GuardianSchoolIdentity)->namesForAccounts($db, $guardianUuids);
            });
        }
        $members->getCollection()->transform(fn (object $member): array => [
            'uuid' => $member->uuid, 'name' => $names[$member->uuid] ?? $member->name, 'email' => $member->email,
            'status' => $member->status, 'account_status' => $member->account_status,
            'roles' => ($roles->get($member->id) ?? collect())->pluck('role_key')->all(),
        ]);

        return response()->json($members)->header('Cache-Control', 'private, no-store');
    }

    public function accessMethods(Request $request, School $school, string $userUuid, CatalogAudit $audit): JsonResponse
    {
        $this->authorizePlugin($request, $school);
        abort_unless(Str::isUuid($userUuid), 404);
        $member = DB::table('school_memberships as membership')
            ->join('users as account', 'account.id', '=', 'membership.user_id')
            ->where('membership.school_id', $school->id)->where('account.uuid', $userUuid)
            ->first(['account.id', 'account.email']);
        abort_if($member === null, 404);

        $identities = UserAuthIdentity::query()->where('user_id', $member->id)->whereNull('revoked_at')
            ->orderBy('provider')->get()->map(fn (UserAuthIdentity $identity): array => [
                'uuid' => $identity->uuid,
                'provider' => $identity->provider,
                'email' => $identity->email_encrypted,
            ])->all();
        $audit->record('school.access_methods_viewed', $request->user()->id, $school->id, 'user', $userUuid, [], ipAddress: $request->ip());

        $attempts = UserIdentityLinkAttempt::query()->where('user_id', $member->id)
            ->whereIn('status', ['pending', 'returned'])->where('expires_at', '>', now())
            ->whereIn('uuid', DB::table('audit_events')->where('action', 'school.identity_link_started')
                ->where('school_id', $school->id)->where('actor_user_id', $request->user()->id)->select('target_id'))
            ->get(['uuid', 'provider', 'status'])->toArray();

        return response()->json(['data' => ['account_email' => $member->email, 'identities' => $identities, 'attempts' => $attempts, 'enabled_providers' => app(ExternalIdentityLinkService::class)->enabledProviderKeys()]])
            ->header('Cache-Control', 'private, no-store');
    }

    private function accessTarget(Request $request, School $school, string $uuid): User
    {
        $this->authorizePlugin($request, $school);
        abort_unless(Str::isUuid($uuid), 404);
        $id = DB::table('school_memberships as membership')->join('users as account', 'account.id', '=', 'membership.user_id')
            ->where('membership.school_id', $school->id)->where('account.uuid', $uuid)->value('account.id');
        abort_if($id === null, 404);

        return User::query()->findOrFail($id);
    }

    public function startAccessLink(Request $request, School $school, string $userUuid, string $provider, ExternalIdentityLinkService $links, ExternalIdentityProviderService $providers, CatalogAudit $audit): JsonResponse
    {
        $target = $this->accessTarget($request, $school, $userUuid);
        try {
            $providers->assertProviderReady($provider);
            $redirect = DB::transaction(function () use ($target, $provider, $request, $school, $links, $providers, $audit) {
                User::query()->whereKey($target->id)->lockForUpdate()->firstOrFail();
                if (UserIdentityLinkAttempt::query()->where('user_id', $target->id)->whereIn('status', ['pending', 'returned'])->where('expires_at', '>', now())->exists()) {
                    throw new DomainException('Ya existe un intento de vinculación activo para esta cuenta.');
                }
                $start = $links->start($target, $provider, $request->ip(), $request->user()->id, $school->id);
                $audit->record('school.identity_link_started', $request->user()->id, $school->id, 'user_identity_link_attempt', $start['attempt']->uuid, ['target_user_uuid' => $target->uuid, 'provider' => $provider], ipAddress: $request->ip());

                return $providers->redirectForState($provider, $start['state'])->getTargetUrl();
            });
        } catch (DomainException $exception) {
            return response()->json(['message' => $exception->getMessage()], 409);
        }
        $request->session()->put('school_identity_launch.'.$school->id.'.'.$target->id, [
            'school_id' => $school->id, 'actor_id' => $request->user()->id, 'target_id' => $target->id,
            'redirect' => $redirect, 'expires' => now()->addMinute()->timestamp,
        ]);

        return response()->json(['data' => ['redirect_url' => route('catalog.school.users.access-methods.launch', [
            'school' => $school->uuid, 'userUuid' => $userUuid,
        ])]])->header('Cache-Control', 'private, no-store');
    }

    public function launchAccessLink(Request $request, School $school, string $userUuid): RedirectResponse
    {
        $target = $this->accessTarget($request, $school, $userUuid);
        $launch = $request->session()->pull('school_identity_launch.'.$school->id.'.'.$target->id);
        abort_unless(is_array($launch) && $launch['school_id'] === $school->id && $launch['actor_id'] === $request->user()->id
            && $launch['target_id'] === $target->id && $launch['expires'] >= now()->timestamp, 404);

        return redirect()->away($launch['redirect'])->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
    }

    public function confirmAccessLink(Request $request, School $school, string $userUuid, string $attemptUuid, ExternalIdentityLinkService $links): JsonResponse
    {
        $target = $this->accessTarget($request, $school, $userUuid);
        $data = $request->validate(['code' => ['required', 'string', 'regex:/\\A[0-9]{8}\\z/']]);
        abort_unless(Str::isUuid($attemptUuid), 404);
        abort_unless(DB::table('audit_events')->where('action', 'school.identity_link_started')->where('school_id', $school->id)
            ->where('actor_user_id', $request->user()->id)->where('target_id', $attemptUuid)->exists(), 404);
        $attempt = UserIdentityLinkAttempt::query()->where('user_id', $target->id)->where('uuid', $attemptUuid)->firstOrFail();
        try {
            $links->confirm($target, $attempt, $data['code'], $request->ip(), $request->user()->id, $school->id);
        } catch (DomainException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        return response()->json(['data' => ['linked' => true]])->header('Cache-Control', 'private, no-store');
    }

    public function cancelAccessLink(Request $request, School $school, string $userUuid, string $attemptUuid, ExternalIdentityLinkService $links): JsonResponse
    {
        $target = $this->accessTarget($request, $school, $userUuid);
        abort_unless(Str::isUuid($attemptUuid), 404);
        abort_unless(DB::table('audit_events')->where('action', 'school.identity_link_started')->where('school_id', $school->id)
            ->where('actor_user_id', $request->user()->id)->where('target_id', $attemptUuid)->exists(), 404);
        $attempt = UserIdentityLinkAttempt::query()->where('user_id', $target->id)->where('uuid', $attemptUuid)->firstOrFail();
        try {
            DB::transaction(fn () => $links->cancel($target, $attempt, $request->ip(), $request->user()->id, $school->id));
        } catch (DomainException $exception) {
            return response()->json(['message' => $exception->getMessage()], 409);
        }

        return response()->json(['data' => ['cancelled' => true]])->header('Cache-Control', 'private, no-store');
    }

    public function revokeAccessLink(Request $request, School $school, string $userUuid, string $identityUuid, CatalogAudit $audit): JsonResponse
    {
        $target = $this->accessTarget($request, $school, $userUuid);
        abort_unless(Str::isUuid($identityUuid), 404);
        DB::transaction(function () use ($target, $identityUuid, $audit, $request, $school) {
            $identity = UserAuthIdentity::query()->where('user_id', $target->id)->where('uuid', $identityUuid)->whereNull('revoked_at')->lockForUpdate()->firstOrFail();
            $identity->update(['revoked_at' => now()]);
            $audit->record('school.identity_link_revoked', $request->user()->id, $school->id, 'user_auth_identity', $identity->uuid,
                ['target_user_uuid' => $target->uuid, 'provider' => $identity->provider], ipAddress: $request->ip());
        });

        return response()->json(['data' => ['revoked' => true]])->header('Cache-Control', 'private, no-store');
    }

    public function updateMembership(Request $request, School $school, string $userUuid, CatalogAudit $audit): JsonResponse
    {
        $this->authorizePlugin($request, $school);
        abort_unless(Str::isUuid($userUuid), 404);
        $data = $request->validate([
            'status' => ['required', Rule::in(['invited', 'active', 'suspended', 'revoked'])],
            'roles' => ['required', 'array', 'min:1', 'max:11'],
            'roles.*' => ['required', 'string', 'distinct', Rule::in(['school_admin', 'school_leadership', 'school_management', 'teacher', 'staff', 'asipro', 'guardian', 'student', 'health_records', 'pie_health_records', 'enrollment_declarations'])],
        ]);
        try {
            $result = DB::transaction(function () use ($request, $school, $userUuid, $audit, $data): string {
                $member = DB::table('school_memberships as membership')->join('users as account', 'account.id', '=', 'membership.user_id')
                    ->where('membership.school_id', $school->id)->where('account.uuid', $userUuid)
                    ->lockForUpdate()->first(['membership.id', 'membership.status', 'membership.joined_at', 'account.status as account_status']);
                if ($member === null) {
                    return 'missing';
                }
                $oldRoles = DB::table('school_membership_roles')->where('membership_id', $member->id)->pluck('role_key')->all();
                $wasAdmin = in_array('school_admin', $oldRoles, true);
                $isAdmin = in_array('school_admin', $data['roles'], true);
                $wasHealth = in_array('health_records', $oldRoles, true);
                $isHealth = in_array('health_records', $data['roles'], true);
                $wasPieHealth = in_array('pie_health_records', $oldRoles, true);
                $isPieHealth = in_array('pie_health_records', $data['roles'], true);
                $wasDeclarations = in_array('enrollment_declarations', $oldRoles, true);
                $isDeclarations = in_array('enrollment_declarations', $data['roles'], true);
                if ($wasAdmin !== $isAdmin || $wasHealth !== $isHealth || $wasPieHealth !== $isPieHealth || $wasDeclarations !== $isDeclarations || ($wasAdmin && $member->status !== $data['status'])) {
                    return 'protected';
                }
                if ($data['status'] === 'active' && $member->account_status !== 'active') {
                    return 'disabled';
                }
                DB::table('school_memberships')->where('id', $member->id)->update([
                    'status' => $data['status'], 'joined_at' => $member->joined_at ?? ($data['status'] === 'active' ? now() : null), 'updated_at' => now(),
                ]);
                DB::table('school_membership_roles')->where('membership_id', $member->id)->whereNotIn('role_key', ['school_admin', 'health_records', 'pie_health_records', 'enrollment_declarations'])->delete();
                foreach (array_diff($data['roles'], ['school_admin', 'health_records', 'pie_health_records', 'enrollment_declarations']) as $role) {
                    DB::table('school_membership_roles')->insert(['membership_id' => $member->id, 'role_key' => $role, 'granted_by_user_id' => $request->user()->id, 'granted_at' => now()]);
                }
                $audit->record('school.membership_changed', $request->user()->id, $school->id, 'user', $userUuid, ['status' => $data['status'], 'roles' => $data['roles']], ipAddress: $request->ip());

                return 'updated';
            });
        } catch (Throwable) {
            abort(503, 'No fue posible actualizar la membresía del colegio.');
        }
        if ($result === 'missing') {
            abort(404);
        }
        if ($result === 'protected') {
            return response()->json(['code' => 'school_admin_protected', 'message' => 'Los permisos protegidos solo los modifica la plataforma.'], 403);
        }
        if ($result === 'disabled') {
            return response()->json(['message' => 'La cuenta de la plataforma está deshabilitada.'], 422);
        }

        return response()->json(['data' => ['user_uuid' => $userUuid, 'status' => $data['status'], 'roles' => $data['roles']]])->header('Cache-Control', 'private, no-store');
    }

    public function staff(Request $request, School $school, SchoolDatabaseResolver $resolver): JsonResponse
    {
        $this->authorizePlugin($request, $school);
        $filters = $request->validate([
            'position' => ['nullable', 'string', 'max:120'],
            'role' => ['nullable', Rule::in(['school_admin', 'school_leadership', 'school_management', 'teacher', 'staff', 'asipro', 'guardian', 'student'])],
            'category' => ['nullable', Rule::in([...array_keys(self::STAFF_CATEGORIES), 'otros'])],
        ]);
        $roleUsers = null;
        if (! empty($filters['role'])) {
            $roleUsers = DB::table('school_memberships as membership')
                ->join('school_membership_roles as roles', 'roles.membership_id', '=', 'membership.id')
                ->join('users as account', 'account.id', '=', 'membership.user_id')
                ->where('membership.school_id', $school->id)->where('roles.role_key', $filters['role'])
                ->pluck('account.uuid')->all();
        }
        try {
            $rows = $this->inSchool($school, $resolver, function (ConnectionInterface $db) use ($filters, $roleUsers) {
                $query = $db->table('gestion_staff as staff')
                    ->join('gestion_people as person', 'person.person_key', '=', 'staff.person_key');
                if (! empty($filters['position'])) {
                    $query->whereExists(fn ($q) => $q->selectRaw('1')->from('gestion_staff_positions as position')
                        ->whereColumn('position.staff_key', 'staff.staff_key')->where('position.title', $filters['position']));
                }
                if (! empty($filters['category'])) {
                    $category = $filters['category'];
                    $titles = $category === 'otros'
                        ? array_merge(...array_values(self::STAFF_CATEGORIES))
                        : self::STAFF_CATEGORIES[$category];
                    $matchingPositions = fn ($q) => $q->selectRaw('1')->from('gestion_staff_positions as category_position')
                        ->whereColumn('category_position.staff_key', 'staff.staff_key')->whereIn('category_position.title', $titles);
                    if ($category === 'otros') {
                        $query->whereNotExists($matchingPositions);
                    } else {
                        $query->whereExists($matchingPositions);
                    }
                }
                if ($roleUsers !== null) {
                    $query->whereIn('staff.platform_user_uuid', $roleUsers);
                }
                $rows = $query->orderBy('person.given_names')->orderBy('staff.staff_key')
                    ->paginate(20, ['staff.staff_key', 'staff.platform_user_uuid', 'person.given_names', 'person.paternal_surname', 'person.maternal_surname', 'person.document_type', 'person.document_number', 'person.birth_date', 'person.email', 'person.phone']);
                $positions = $db->table('gestion_staff_positions')->whereIn('staff_key', $rows->getCollection()->pluck('staff_key'))
                    ->orderBy('title')->get(['staff_key', 'title'])->groupBy('staff_key');
                $pendingRoles = $db->getSchemaBuilder()->hasTable('gestion_staff_import_pending_roles')
                    ? $db->table('gestion_staff_import_items as item')->join('gestion_staff_import_pending_roles as role', 'role.import_item_key', '=', 'item.import_item_key')->whereIn('item.staff_key', $rows->getCollection()->pluck('staff_key'))->orderBy('role.role_key')->get(['item.staff_key', 'role.role_key'])->groupBy('staff_key') : collect();
                $rows->getCollection()->transform(function (object $row) use ($positions, $pendingRoles): object {
                    $row->positions = ($positions->get($row->staff_key) ?? collect())->pluck('title')->all();
                    $row->pending_import_roles = ($pendingRoles->get($row->staff_key) ?? collect())->pluck('role_key')->all();

                    return $row;
                });

                return $rows;
            });
        } catch (QueryException) {
            abort(503, 'No fue posible acceder a usuarios del colegio.');
        }
        $accountUuids = DB::table('users as account')
            ->join('school_memberships as membership', 'membership.user_id', '=', 'account.id')
            ->where('membership.school_id', $school->id)
            ->whereIn('account.uuid', $rows->getCollection()->pluck('platform_user_uuid')->filter())
            ->pluck('account.uuid')->all();
        $invitations = DB::table('school_invitations')->where('school_id', $school->id)
            ->whereIn('staff_key', $rows->getCollection()->pluck('staff_key'))
            ->orderByDesc('id')->get(['staff_key', 'status', 'expires_at'])->unique('staff_key')->keyBy('staff_key');
        $rows->getCollection()->transform(function (object $row) use ($accountUuids, $invitations): object {
            if ($row->platform_user_uuid !== null && ! in_array($row->platform_user_uuid, $accountUuids, true)) {
                $row->platform_user_uuid = null;
            }
            $invitation = $invitations->get($row->staff_key);
            $row->invitation_status = $invitation?->status;
            if ($invitation !== null && $invitation->status === 'pending' && now()->greaterThanOrEqualTo($invitation->expires_at)) {
                $row->invitation_status = 'expired';
            }

            return $row;
        });

        return response()->json($rows)->header('Cache-Control', 'private, no-store');
    }

    public function link(Request $request, School $school, string $staffKey, SchoolDatabaseResolver $resolver): JsonResponse
    {
        $this->authorizePlugin($request, $school);
        abort_unless(Str::isUlid($staffKey), 404);
        $data = $request->validate(['user_uuid' => ['present', 'nullable', 'uuid']]);
        $userUuid = $data['user_uuid'];
        if ($userUuid !== null) {
            $member = DB::table('school_memberships as membership')->join('users as account', 'account.id', '=', 'membership.user_id')
                ->where('membership.school_id', $school->id)->where('account.uuid', $userUuid)
                ->whereIn('membership.status', ['active', 'invited'])->where('account.status', 'active')->exists();
            if (! $member) {
                return response()->json(['message' => 'La cuenta no está disponible en este colegio.'], 422);
            }
        }
        try {
            $result = $this->inSchool($school, $resolver, fn (ConnectionInterface $db) => $db->transaction(function () use ($db, $staffKey, $userUuid, $request): string {
                $staff = $db->table('gestion_staff')->where('staff_key', $staffKey)->lockForUpdate()->first(['platform_user_uuid']);
                if ($staff === null) {
                    return 'missing';
                }
                if ($staff->platform_user_uuid === $userUuid) {
                    return 'unchanged';
                }
                if ($userUuid !== null && $db->table('gestion_staff')->where('platform_user_uuid', $userUuid)->where('staff_key', '!=', $staffKey)->exists()) {
                    return 'duplicate';
                }
                $db->table('gestion_staff')->where('staff_key', $staffKey)->update(['platform_user_uuid' => $userUuid, 'updated_at' => now()]);
                $db->table('gestion_audit_events')->insert([
                    'audit_event_key' => (string) Str::ulid(), 'actor_platform_user_uuid' => $request->user()->uuid,
                    'actor_staff_key' => null, 'action' => $userUuid === null ? 'school_users.account_unlinked' : 'school_users.account_linked',
                    'target_type' => 'staff', 'target_key' => $staffKey, 'metadata_json' => null,
                    'ip_address' => $request->ip(), 'occurred_at' => now(),
                ]);

                return 'updated';
            }));
        } catch (QueryException $exception) {
            if (in_array((string) $exception->getCode(), ['23000', '23505'], true)
                && (str_contains($exception->getMessage(), 'gestion_staff_platform_user_unique') || str_contains($exception->getMessage(), 'gestion_staff.platform_user_uuid'))) {
                return response()->json(['message' => 'Esta cuenta ya está vinculada a otra persona del colegio.'], 409);
            }
            abort(503, 'No fue posible acceder a usuarios del colegio.');
        }
        if ($result === 'missing') {
            abort(404);
        }
        if ($result === 'duplicate') {
            return response()->json(['message' => 'Esta cuenta ya está vinculada a otra persona del colegio.'], 409);
        }

        return response()->json(['data' => ['staff_key' => $staffKey, 'user_uuid' => $userUuid]])->header('Cache-Control', 'private, no-store');
    }

    public function authorizePlugin(Request $request, School $school): void
    {
        $admin = $school->status === 'active' && DB::table('school_memberships as membership')
            ->join('school_membership_roles as role', 'role.membership_id', '=', 'membership.id')
            ->where('membership.school_id', $school->id)->where('membership.user_id', $request->user()->id)
            ->where('membership.status', 'active')->where('role.role_key', 'school_admin')->exists();
        abort_unless($admin, 403);
        $enabled = DB::table('school_modules as installation')->join('platform_modules as module', 'module.id', '=', 'installation.platform_module_id')
            ->where('installation.school_id', $school->id)->whereColumn('installation.module_key', 'module.module_key')
            ->whereIn('module.module_key', ['directory', 'school-users'])->whereIn('module.status', ['available', 'experimental'])
            ->where('installation.status', 'enabled')->where('installation.is_enabled', true)->distinct()->count('module.module_key');
        abort_unless($enabled === 2, 403);
    }

    private function inSchool(School $school, SchoolDatabaseResolver $resolver, callable $operation): mixed
    {
        $connectionName = null;
        try {
            $connectionName = $resolver->connectionName($school, 'gestion');

            return $operation(DB::connection($connectionName));
        } catch (QueryException $exception) {
            throw $exception;
        } catch (Throwable) {
            abort(503, 'No fue posible acceder a usuarios del colegio.');
        } finally {
            if ($connectionName !== null) {
                $resolver->disconnect($connectionName);
            }
        }
    }
}
