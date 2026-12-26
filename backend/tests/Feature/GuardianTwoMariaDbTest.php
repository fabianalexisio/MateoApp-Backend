<?php

namespace Tests\Feature;

use App\Enrollment\GuardianAccountEditor;
use App\Enrollment\GuardianAccountProvisioner;
use App\Enrollment\PreEnrollmentCipher;
use App\Enrollment\PreEnrollmentGuardianLinks;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class GuardianTwoMariaDbTest extends TestCase
{
    public function test_provision_edit_and_sibling_links_with_two_mariadb_connections(): void
    {
        if (getenv('MATEO_GUARDIAN_MARIADB') !== '1') {
            $this->markTestSkipped('Requires isolated synthetic MariaDB.');
        }
        $socket = dirname(base_path()).'/.experiments/guardian-mariadb/db.sock';
        self::assertFileExists($socket);
        $base = ['driver' => 'mysql', 'unix_socket' => $socket, 'username' => 'root', 'password' => '', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => '', 'strict' => true];
        config(['database.connections.guardian_catalog_test' => [...$base, 'database' => 'guardian_catalog_synthetic'], 'database.connections.guardian_gestion_test' => [...$base, 'database' => 'guardian_gestion_synthetic']]);
        DB::setDefaultConnection('guardian_catalog_test');
        $catalog = DB::connection();
        $db = DB::connection('guardian_gestion_test');
        self::assertSame(0, $db->table('gestion_installations')->count());
        self::assertSame(0, $catalog->table('users')->count());
        $schoolUuid = (string) Str::uuid();
        $actorUuid = (string) Str::uuid();
        $schoolId = $catalog->table('schools')->insertGetId(['uuid' => $schoolUuid, 'code' => 'SYNTH', 'slug' => 'synth', 'name' => 'Synthetic', 'status' => 'active']);
        $actorId = $catalog->table('users')->insertGetId(['uuid' => $actorUuid, 'name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'synthetic', 'status' => 'active']);
        $db->table('gestion_installations')->insert(['installation_id' => 1, 'school_uuid' => $schoolUuid, 'schema_version' => 'synthetic']);
        $establishment = (string) Str::ulid();
        $year = (string) Str::ulid();
        $db->table('gestion_establishments')->insert(['establishment_key' => $establishment, 'official_name' => 'Colegio sintético']);
        $db->table('gestion_academic_years')->insert(['academic_year_key' => $year, 'establishment_key' => $establishment, 'year_number' => 2027, 'starts_on' => '2027-03-01', 'ends_on' => '2027-12-20']);
        $cipher = new PreEnrollmentCipher(['v1' => base64_encode(random_bytes(32))]);
        $keys = [(string) Str::ulid(), (string) Str::ulid()];
        foreach ($keys as $index => $pre) {
            $db->table('gestion_pre_enrollments')->insert(['pre_enrollment_key' => $pre, 'academic_year_key' => $year, 'source_system' => 'test', 'source_id' => (string) $index, 'status' => 'pending', 'created_by_platform_user_uuid' => $actorUuid]);
            $encrypted = $cipher->encrypt(['guardians' => [['given_names' => 'Persona Ejemplo', 'document_number' => '11.111.111-1', 'is_primary_contact' => true]]], $schoolUuid, $pre, 1, 'v1');
            $db->table('gestion_pre_enrollment_revisions')->insert(['pre_enrollment_key' => $pre, 'revision_number' => 1, 'payload_ciphertext' => $encrypted['ciphertext'], 'payload_sha256' => $encrypted['sha256'], 'encryption_key_version' => 'v1', 'recorded_by_platform_user_uuid' => $actorUuid]);
        }
        $result = (new GuardianAccountProvisioner($cipher))->create($db, $schoolId, $schoolUuid, $year, $keys[0], 1, 'persona.ejemplo', 'ExamplePassword14!', $actorId, $actorUuid, null);
        app(GuardianAccountEditor::class)->update($schoolId, $result['account_uuid'], $actorId, ['username' => 'nuevo.ejemplo'], null);
        self::assertSame('nuevo.ejemplo', $catalog->table('users')->where('uuid', $result['account_uuid'])->value('username'));
        $links = new PreEnrollmentGuardianLinks($cipher);
        self::assertSame($result['account_uuid'], $links->verifiedAccount($db, $schoolUuid, $year, $keys[1], 1));
        $links->link($db, $schoolUuid, $year, $keys[1], 1, $result['account_uuid'], $actorUuid, null);
        self::assertSame(2, $db->table('gestion_pre_guardian_links')->where('status', 'active')->count());
        self::assertSame('active', $catalog->table('users')->where('uuid', $result['account_uuid'])->value('status'));
        $links->unlink($db, $year, $keys[0], $result['guardian_link_key'], $actorUuid, null);
        self::assertSame(1, $db->table('gestion_pre_guardian_links')->where('status', 'active')->count());
    }
}
