<?php

namespace App\Http\Controllers\Api\V1\School;

use App\Http\Controllers\Controller;
use App\Models\School;
use App\Rules\ChileanRut;
use App\SchoolDatabaseResolver;
use App\StaffImportXlsx;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/** Directorio mínimo de personal: la autorización precede a toda conexión escolar. */
class DirectoryStaffController extends Controller
{
    public function parseImportXlsx(Request $request, School $school, StaffImportXlsx $reader): JsonResponse
    {
        $this->authorizeSchool($request, $school);
        $data = $request->validate(['file' => ['required', 'file', 'max:1024', 'extensions:xlsx']]);
        try {
            $rows = $reader->read($data['file']->getRealPath());
        } catch (\InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['file' => $exception->getMessage()]);
        }

        return response()->json(['data' => ['rows' => $rows]])->header('Cache-Control', 'private, no-store');
    }

    public function previewImport(Request $request, School $school, SchoolDatabaseResolver $resolver): JsonResponse
    {
        $this->authorizeSchool($request, $school);
        $data = $this->validateImportRequest($request);
        $result = $this->withSchoolDatabase($school, $resolver, function (ConnectionInterface $db) use ($school, $data): array {
            $this->assertImportInstallation($db, $school);

            return $this->reviewImport($db, $data);
        });

        return response()->json(['data' => $result])->header('Cache-Control', 'private, no-store');
    }

    public function import(Request $request, School $school, SchoolDatabaseResolver $resolver): JsonResponse
    {
        $this->authorizeSchool($request, $school);
        $data = $this->validateImportRequest($request);
        $result = $this->withSchoolDatabase($school, $resolver, fn (ConnectionInterface $db) => $db->transaction(function () use ($db, $school, $data, $request): array {
            $this->assertImportInstallation($db, $school, true);
            $review = $this->reviewImport($db, $data);
            if ($review['blocking'] !== 0) {
                throw ValidationException::withMessages(['rows' => 'El lote contiene observaciones; revisa nuevamente antes de importar.']);
            }
            $batch = (string) Str::ulid();
            foreach ($review['rows'] as $row) {
                $person = (string) Str::ulid();
                $staff = (string) Str::ulid();
                $item = (string) Str::ulid();
                $value = $row['values'];
                $now = now();
                $db->table('gestion_people')->insert(['person_key' => $person, 'given_names' => $value['given_names'], 'paternal_surname' => $value['paternal_surname'] ?: null, 'maternal_surname' => $value['maternal_surname'] ?: null, 'document_type' => $value['document_type'], 'document_number' => $value['document_number'], 'email' => $value['email'], 'birth_date' => $value['birth_date'] ?: null, 'phone' => $value['phone'] ?: null, 'created_at' => $now, 'updated_at' => $now]);
                $db->table('gestion_staff')->insert(['staff_key' => $staff, 'person_key' => $person, 'employment_status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
                $this->replacePositions($db, $staff, $value['positions']);
                $db->table('gestion_staff_import_items')->insert(['import_item_key' => $item, 'batch_key' => $batch, 'source_system' => $data['source_system'], 'source_id' => $value['source_id'], 'staff_key' => $staff, 'imported_by_platform_user_uuid' => $request->user()->uuid, 'imported_at' => $now]);
                foreach ($value['roles'] as $role) {
                    $db->table('gestion_staff_import_pending_roles')->insert(['import_item_key' => $item, 'role_key' => $role]);
                }
                $this->audit($db, $request, 'directory.staff_imported', $staff);
            }

            return ['batch_key' => $batch, 'imported' => count($review['rows'])];
        }));

        return response()->json(['data' => $result], 201)->header('Cache-Control', 'private, no-store');
    }

    private function validateImportRequest(Request $request): array
    {
        return $request->validate([
            'source_system' => ['required', 'string', 'max:40', 'regex:/\A[a-z0-9_-]+\z/'],
            'rows' => ['required', 'array', 'min:1', 'max:250'],
            'rows.*' => ['required', 'array:source_id,given_names,paternal_surname,maternal_surname,document_type,document_number,email,birth_date,phone,positions,roles'],
        ]);
    }

    private function assertImportInstallation(ConnectionInterface $db, School $school, bool $lock = false): void
    {
        $query = $db->table('gestion_installations')->where('installation_id', 1);
        $installation = ($lock ? $query->lockForUpdate() : $query)->first(['school_uuid']);
        abort_unless($installation !== null && hash_equals($school->uuid, $installation->school_uuid), 403);
    }

    private function reviewImport(ConnectionInterface $db, array $data): array
    {
        $rows = [];
        $seenIds = $seenDocuments = $seenEmails = [];
        foreach ($data['rows'] as $index => $input) {
            $validator = Validator::make($input, [
                'source_id' => ['required', 'string', 'max:80'],
                'given_names' => ['required', 'string', 'max:160'],
                'paternal_surname' => ['nullable', 'string', 'max:100', 'required_without:maternal_surname'],
                'maternal_surname' => ['nullable', 'string', 'max:100', 'required_without:paternal_surname'],
                'document_type' => ['required', Rule::in(['rut', 'passport', 'other'])],
                'document_number' => ['required', 'string', 'max:30'],
                'email' => ['required', 'email', 'max:191'],
                'birth_date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
                'phone' => ['nullable', 'string', 'max:40'],
                'positions' => ['required', 'array', 'min:1', 'max:20'],
                'positions.*' => ['required', 'string', 'max:120', 'distinct:ignore_case'],
                'roles' => ['required', 'array', 'min:1', 'max:5'],
                'roles.*' => ['required', 'distinct', Rule::in(['school_leadership', 'school_management', 'teacher', 'staff', 'asipro'])],
            ]);
            $issues = $validator->errors()->all();
            if ($issues !== []) {
                $rows[] = ['index' => $index, 'values' => $input, 'issues' => $issues];

                continue;
            }
            $value = $validator->validated();
            foreach (['source_id', 'given_names', 'paternal_surname', 'maternal_surname', 'document_type', 'document_number', 'email', 'birth_date', 'phone'] as $field) {
                $value[$field] = trim((string) ($value[$field] ?? ''));
            }
            $value['email'] = mb_strtolower($value['email']);
            $value['positions'] = array_map('trim', $value['positions']);
            if ($value['source_id'] === '' || $value['given_names'] === '' || ($value['paternal_surname'] === '' && $value['maternal_surname'] === '')) {
                $issues[] = 'Completa el identificador de origen, los nombres y al menos un apellido.';
            }
            if (in_array('', $value['positions'], true) || count(array_unique(array_map('mb_strtolower', $value['positions']))) !== count($value['positions'])) {
                $issues[] = 'Revisa los cargos vacíos o repetidos.';
            }
            if ($value['document_type'] === 'rut') {
                if (! preg_match('/\A[0-9.kK\-\s]+\z/u', $value['document_number'])) {
                    $issues[] = 'El RUN no es válido.';
                }
                $run = strtoupper((string) preg_replace('/[^0-9k]/i', '', $value['document_number']));
                $body = ltrim(substr($run, 0, -1), '0');
                $value['document_number'] = ($body ?: '0').'-'.substr($run, -1);
                if (Validator::make(['run' => $value['document_number']], ['run' => [new ChileanRut]])->fails()) {
                    $issues[] = 'El RUN no es válido.';
                }
            }
            $documentKey = $value['document_type'].':'.mb_strtolower($value['document_number']);
            foreach ([[$value['source_id'], &$seenIds, 'Identificador de origen repetido.'], [$documentKey, &$seenDocuments, 'Documento repetido en el archivo.'], [$value['email'], &$seenEmails, 'Correo repetido en el archivo.']] as [$key, &$seen, $message]) {
                if (isset($seen[$key])) {
                    $issues[] = $message;
                }
                $seen[$key] = true;
            }
            unset($seen);
            if ($db->table('gestion_staff_import_items')->where('source_system', $data['source_system'])->where('source_id', $value['source_id'])->exists()) {
                $issues[] = 'Este identificador ya fue importado.';
            }
            try {
                $this->assertDocumentAvailable($db, $value);
            } catch (ValidationException) {
                $issues[] = 'El documento ya existe en el colegio.';
            }
            if ($db->table('gestion_people')->whereRaw('LOWER(email) = ?', [$value['email']])->exists() || DB::table('users')->whereRaw('LOWER(email) = ?', [$value['email']])->exists()) {
                $issues[] = 'El correo ya existe y requiere conciliación.';
            }
            $rows[] = ['index' => $index, 'values' => $value, 'issues' => $issues];
        }

        return ['rows' => $rows, 'blocking' => count(array_filter($rows, fn ($row) => $row['issues'] !== []))];
    }

    public function index(Request $request, School $school, SchoolDatabaseResolver $resolver): JsonResponse
    {
        $this->authorizeSchool($request, $school);
        $rows = $this->withSchoolDatabase($school, $resolver, function (ConnectionInterface $db) {
            $rows = $db->table('gestion_staff as staff')
                ->join('gestion_people as person', 'person.person_key', '=', 'staff.person_key')
                ->orderBy('person.given_names')->orderBy('staff.staff_key')
                ->paginate(20, ['staff.staff_key', 'staff.employment_status', 'person.given_names', 'person.paternal_surname', 'person.maternal_surname', 'person.document_type', 'person.document_number', 'person.birth_date', 'person.email', 'person.phone']);
            $positions = $db->table('gestion_staff_positions')->whereIn('staff_key', $rows->getCollection()->pluck('staff_key'))
                ->orderBy('title')->get(['staff_key', 'title'])->groupBy('staff_key');
            $rows->getCollection()->transform(function (object $row) use ($positions) {
                $row->positions = ($positions->get($row->staff_key) ?? collect())->pluck('title')->all();

                return $row;
            });

            return $rows;
        });

        return response()->json($rows)->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, School $school, SchoolDatabaseResolver $resolver): JsonResponse
    {
        $this->authorizeSchool($request, $school);
        $data = $this->validateNames($request);
        $positions = $this->validatePositions($request);
        $registration = $request->validate(['registration_key' => ['sometimes', 'ulid']]);
        $staffKey = $registration['registration_key'] ?? (string) Str::ulid();
        $personKey = (string) Str::ulid();

        $this->withSchoolDatabase($school, $resolver, fn (ConnectionInterface $db) => $db->transaction(function () use ($db, $data, $positions, $request, $staffKey, $personKey): void {
            $existing = $db->table('gestion_staff as staff')->join('gestion_people as person', 'person.person_key', '=', 'staff.person_key')
                ->where('staff.staff_key', $staffKey)->lockForUpdate()->first(['person.*']);
            if ($existing !== null) {
                $storedPositions = $db->table('gestion_staff_positions')->where('staff_key', $staffKey)->orderBy('title')->pluck('title')->all();
                $submittedPositions = $positions ?? [];
                sort($storedPositions);
                sort($submittedPositions);
                foreach ($data as $key => $value) {
                    if (($existing->{$key} ?? null) !== $value) {
                        throw ValidationException::withMessages(['registration_key' => 'El registro ya existe con otros datos.']);
                    }
                }
                if ($storedPositions !== $submittedPositions) {
                    throw ValidationException::withMessages(['registration_key' => 'El registro ya existe con otros cargos.']);
                }

                return;
            }
            $this->assertDocumentAvailable($db, $data);
            $now = now();
            $db->table('gestion_people')->insert(['person_key' => $personKey, ...$data, 'created_at' => $now, 'updated_at' => $now]);
            $db->table('gestion_staff')->insert(['staff_key' => $staffKey, 'person_key' => $personKey, 'employment_status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
            $this->replacePositions($db, $staffKey, $positions);
            $this->audit($db, $request, 'directory.staff_created', $staffKey);
        }));

        return response()->json(['data' => ['staff_key' => $staffKey, ...$data, 'positions' => $positions ?? [], 'employment_status' => 'active']], 201)
            ->header('Cache-Control', 'private, no-store');
    }

    public function update(Request $request, School $school, string $staffKey, SchoolDatabaseResolver $resolver): JsonResponse
    {
        $this->authorizeSchool($request, $school);
        if (! Str::isUlid($staffKey)) {
            abort(404);
        }
        $data = $this->validateNames($request);
        $positions = $this->validatePositions($request);
        $found = $this->withSchoolDatabase($school, $resolver, fn (ConnectionInterface $db) => $db->transaction(function () use ($db, $data, $positions, $request, $staffKey): bool {
            $staff = $db->table('gestion_staff')->where('staff_key', $staffKey)->lockForUpdate()->first(['person_key']);
            if ($staff === null) {
                return false;
            }
            $this->assertDocumentAvailable($db, $data, $staff->person_key);
            $db->table('gestion_people')->where('person_key', $staff->person_key)->update([...$data, 'updated_at' => now()]);
            $this->replacePositions($db, $staffKey, $positions);
            $this->audit($db, $request, 'directory.staff_updated', $staffKey);

            return true;
        }));
        if (! $found) {
            abort(404);
        }

        return response()->json(['data' => ['staff_key' => $staffKey, ...$data]])->header('Cache-Control', 'private, no-store');
    }

    /** @return list<string>|null */
    private function validatePositions(Request $request): ?array
    {
        if (! $request->exists('positions')) {
            return null;
        }
        $data = $request->validate([
            'positions' => ['present', 'array', 'max:20'],
            'positions.*' => ['required', 'string', 'max:120', 'regex:/\S/u'],
        ]);
        $positions = array_map('trim', $data['positions']);
        if (count(array_unique(array_map('mb_strtolower', $positions))) !== count($positions)) {
            throw ValidationException::withMessages(['positions' => 'No repitas un cargo para la misma persona.']);
        }

        return $positions;
    }

    /** @param list<string>|null $positions */
    private function replacePositions(ConnectionInterface $db, string $staffKey, ?array $positions): void
    {
        if ($positions === null) {
            return;
        }
        $db->table('gestion_staff_positions')->where('staff_key', $staffKey)->delete();
        foreach ($positions as $title) {
            $db->table('gestion_staff_positions')->insert([
                'position_key' => (string) Str::ulid(), 'staff_key' => $staffKey, 'title' => $title,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    private function authorizeSchool(Request $request, School $school): void
    {
        $allowed = $school->status === 'active' && DB::table('school_memberships as membership')
            ->join('school_membership_roles as roles', 'roles.membership_id', '=', 'membership.id')
            ->where('membership.school_id', $school->id)->where('membership.user_id', $request->user()->id)
            ->where('membership.status', 'active')->where('roles.role_key', 'school_admin')->exists();
        if (! $allowed) {
            abort(403, 'Acceso al directorio denegado.');
        }
        $enabled = DB::table('school_modules as installation')
            ->join('platform_modules as module', 'module.id', '=', 'installation.platform_module_id')
            ->where('installation.school_id', $school->id)->where('installation.module_key', 'directory')
            ->where('module.module_key', 'directory')->whereIn('module.status', ['available', 'experimental'])
            ->where('installation.status', 'enabled')->where('installation.is_enabled', true)->exists();
        if (! $enabled) {
            abort(403, 'Directorio no habilitado para este colegio.');
        }
    }

    /** @return array<string, string|null> */
    private function validateNames(Request $request): array
    {
        if ($request->has('document_type') || $request->has('document_number')) {
            $type = $request->input('document_type');
            $number = $request->input('document_number');
            if (($type === null || trim((string) $type) === '') !== ($number === null || trim((string) $number) === '')) {
                throw ValidationException::withMessages(['document_number' => 'Ingresa el tipo y número de documento juntos.']);
            }
            if (is_string($type) && strtolower($type) === 'rut' && is_string($number)) {
                if (! preg_match('/\A[0-9.kK\-\s]+\z/u', $number)) {
                    throw ValidationException::withMessages(['document_number' => 'Ingresa un RUT válido.']);
                }
                $compact = strtoupper((string) preg_replace('/[^0-9K]/i', '', $number));
                if (strlen($compact) > 1) {
                    $body = ltrim(substr($compact, 0, -1), '0');
                    $request->merge(['document_type' => 'rut', 'document_number' => ($body === '' ? '0' : $body).'-'.substr($compact, -1)]);
                }
            }
        }
        $data = $request->validate([
            'given_names' => ['required', 'string', 'max:160', 'regex:/\S/u'],
            'paternal_surname' => ['nullable', 'string', 'max:100'],
            'maternal_surname' => ['nullable', 'string', 'max:100'],
            'document_type' => ['sometimes', 'nullable', 'string', 'max:20', 'regex:/\A[a-zA-Z0-9_-]+\z/'],
            'document_number' => ['sometimes', 'nullable', 'string', 'max:30', ...($request->input('document_type') === 'rut' ? [new ChileanRut] : [])],
            'birth_date' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'email' => ['sometimes', 'nullable', 'email:rfc', 'max:255'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:40'],
        ]);

        $result = [
            'given_names' => trim($data['given_names']),
            'paternal_surname' => isset($data['paternal_surname']) ? (trim($data['paternal_surname']) ?: null) : null,
            'maternal_surname' => isset($data['maternal_surname']) ? (trim($data['maternal_surname']) ?: null) : null,
        ];
        foreach (['document_type', 'document_number', 'birth_date', 'email', 'phone'] as $field) {
            if (array_key_exists($field, $data)) {
                $result[$field] = isset($data[$field]) ? (trim($data[$field]) ?: null) : null;
            }
        }

        return $result;
    }

    /** @param array<string, string|null> $data */
    private function assertDocumentAvailable(ConnectionInterface $db, array $data, ?string $exceptPerson = null): void
    {
        if (empty($data['document_type']) || empty($data['document_number'])) {
            return;
        }
        $query = $db->table('gestion_people')->where('document_type', $data['document_type']);
        if ($exceptPerson !== null) {
            $query->where('person_key', '!=', $exceptPerson);
        }
        if ($data['document_type'] === 'rut') {
            $expected = ltrim(str_replace('-', '', $data['document_number']), '0');
            $duplicate = $query->select('document_number')->whereNotNull('document_number')->cursor()->contains(function (object $person) use ($expected): bool {
                $normalized = strtoupper((string) preg_replace('/[^0-9K]/i', '', (string) $person->document_number));

                return ltrim($normalized, '0') === $expected;
            });
        } else {
            $duplicate = $query->where('document_number', $data['document_number'])->exists();
        }
        if ($duplicate) {
            throw ValidationException::withMessages(['document_number' => 'Este documento ya está registrado en el colegio.']);
        }
    }

    private function audit(ConnectionInterface $db, Request $request, string $action, string $staffKey): void
    {
        $db->table('gestion_audit_events')->insert([
            'audit_event_key' => (string) Str::ulid(), 'actor_platform_user_uuid' => $request->user()->uuid,
            'actor_staff_key' => null, 'action' => $action, 'target_type' => 'staff', 'target_key' => $staffKey,
            'metadata_json' => null, 'ip_address' => $request->ip(), 'occurred_at' => now(),
        ]);
    }

    private function withSchoolDatabase(School $school, SchoolDatabaseResolver $resolver, callable $operation): mixed
    {
        $connectionName = null;
        try {
            $connectionName = $resolver->connectionName($school, 'gestion');

            return $operation(DB::connection($connectionName));
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (HttpExceptionInterface $exception) {
            throw $exception;
        } catch (QueryException $exception) {
            $message = $exception->getMessage();
            if (in_array((string) $exception->getCode(), ['23000', '23505'], true)
                && (str_contains($message, 'gestion_staff_positions_staff_title_unique') || str_contains($message, 'gestion_staff_positions.staff_key'))) {
                throw ValidationException::withMessages(['positions' => 'No repitas un cargo para la misma persona.']);
            }
            if (in_array((string) $exception->getCode(), ['23000', '23505'], true)
                && (str_contains($message, 'gestion_people_document_unique') || str_contains($message, 'gestion_people.document_type'))) {
                throw ValidationException::withMessages(['document_number' => 'Este documento ya está registrado en el colegio.']);
            }
            abort(503, 'No fue posible acceder al directorio del colegio.');
        } catch (Throwable) {
            // No revelar host, nombre de BD, credenciales ni datos personales.
            abort(503, 'No fue posible acceder al directorio del colegio.');
        } finally {
            if ($connectionName !== null) {
                $resolver->disconnect($connectionName);
            }
        }
    }
}
