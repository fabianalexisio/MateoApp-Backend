<?php

namespace Tests\Feature;

use App\Enrollment\GuardianAccountProvisioner;
use App\Enrollment\PreEnrollmentCipher;
use App\Enrollment\PreEnrollmentGuardianLinks;
use App\Models\School;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\CatalogTestCase;

class GuardianAccountMariaDbTest extends CatalogTestCase
{
    public function test_creates_and_links_siblings_on_isolated_mariadb(): void
    {
        if (getenv('MATEO_GUARDIAN_MARIADB') !== '1') {
            $this->markTestSkipped('Requires the isolated synthetic MariaDB server.');
        }
        $socket = dirname(base_path()).'/.experiments/guardian-mariadb/db.sock';
        self::assertFileExists($socket);
        config(['database.connections.guardian_mariadb' => ['driver' => 'mysql', 'unix_socket' => $socket, 'database' => 'guardian_synthetic', 'username' => 'root', 'password' => '', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => '', 'strict' => true]]);
        $db = DB::connection('guardian_mariadb');
        self::assertSame('guardian_synthetic', $db->getDatabaseName());
        self::assertSame(0, $db->table('gestion_installations')->count());
        $school = School::factory()->create(['status' => 'active']);
        $actor = User::factory()->create();
        $db->table('gestion_installations')->insert(['installation_id' => 1, 'school_uuid' => $school->uuid, 'schema_version' => 'synthetic']);
        $establishment = (string) Str::ulid();
        $year = (string) Str::ulid();
        $db->table('gestion_establishments')->insert(['establishment_key' => $establishment, 'official_name' => 'Colegio sintético']);
        $db->table('gestion_academic_years')->insert(['academic_year_key' => $year, 'establishment_key' => $establishment, 'year_number' => 2027, 'starts_on' => '2027-03-01', 'ends_on' => '2027-12-20']);
        $cipher = new PreEnrollmentCipher(['v1' => base64_encode(random_bytes(32))]);
        $keys = [(string) Str::ulid(), (string) Str::ulid()];
        foreach ($keys as $index => $pre) {
            $db->table('gestion_pre_enrollments')->insert(['pre_enrollment_key' => $pre, 'academic_year_key' => $year, 'source_system' => 'test', 'source_id' => (string) $index, 'status' => 'pending', 'created_by_platform_user_uuid' => $actor->uuid]);
            $encrypted = $cipher->encrypt(['guardians' => [['given_names' => 'Persona Ejemplo', 'document_number' => '11.111.111-1', 'is_primary_contact' => true]]], $school->uuid, $pre, 1, 'v1');
            $db->table('gestion_pre_enrollment_revisions')->insert(['pre_enrollment_key' => $pre, 'revision_number' => 1, 'payload_ciphertext' => $encrypted['ciphertext'], 'payload_sha256' => $encrypted['sha256'], 'encryption_key_version' => 'v1', 'recorded_by_platform_user_uuid' => $actor->uuid]);
        }
        $result = (new GuardianAccountProvisioner($cipher))->create($db, $school->id, $school->uuid, $year, $keys[0], 1, 'persona.ejemplo', 'ExamplePassword14!', $actor->id, $actor->uuid, null);
        $links = new PreEnrollmentGuardianLinks($cipher);
        self::assertSame($result['account_uuid'], $links->verifiedAccount($db, $school->uuid, $year, $keys[1], 1));
        $links->link($db, $school->uuid, $year, $keys[1], 1, $result['account_uuid'], $actor->uuid, null);
        self::assertSame(2, $db->table('gestion_pre_guardian_links')->where('status', 'active')->count());
        self::assertSame('active', DB::table('users')->where('uuid', $result['account_uuid'])->value('status'));
        $links->unlink($db, $year, $keys[0], $result['guardian_link_key'], $actor->uuid, null);
        self::assertSame(1, $db->table('gestion_pre_guardian_links')->where('status', 'active')->count());
    }
}
