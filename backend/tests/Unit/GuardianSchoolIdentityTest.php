<?php

namespace Tests\Unit;

use App\Enrollment\GuardianSchoolIdentity;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class GuardianSchoolIdentityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        self::assertSame(':memory:', DB::connection()->getDatabaseName());
        Schema::create('gestion_people', fn (Blueprint $t) => [$t->string('person_key')->primary(), $t->string('given_names'), $t->string('paternal_surname')->nullable(), $t->string('maternal_surname')->nullable(), $t->string('first_given_name')->nullable(), $t->string('other_given_names')->nullable(), $t->string('document_type')->nullable(), $t->string('document_number')->nullable(), $t->string('email')->nullable(), $t->string('phone')->nullable(), $t->timestamp('updated_at')->nullable()]);
        Schema::create('gestion_guardians', fn (Blueprint $t) => [$t->string('guardian_key'), $t->string('person_key')]);
        Schema::create('gestion_guardian_account_links', fn (Blueprint $t) => [$t->string('guardian_account_link_key'), $t->string('guardian_key'), $t->string('platform_user_uuid'), $t->string('status'), $t->timestamp('revoked_at')->nullable()]);
        Schema::create('gestion_pre_guardian_links', fn (Blueprint $t) => [$t->string('pre_enrollment_key'), $t->integer('revision_number'), $t->string('guardian_account_link_key'), $t->string('status'), $t->timestamp('revoked_at')->nullable()]);
        DB::table('gestion_people')->insert(['person_key' => 'p1', 'given_names' => 'Ana', 'paternal_surname' => 'Pérez', 'document_type' => 'rut', 'document_number' => '11111111-1']);
        DB::table('gestion_guardians')->insert(['guardian_key' => 'g1', 'person_key' => 'p1']);
        DB::table('gestion_guardian_account_links')->insert(['guardian_account_link_key' => 'a1', 'guardian_key' => 'g1', 'platform_user_uuid' => 'user1', 'status' => 'active']);
        DB::table('gestion_pre_guardian_links')->insert(['pre_enrollment_key' => 'pre1', 'revision_number' => 1, 'guardian_account_link_key' => 'a1', 'status' => 'active']);
    }

    public function test_explicit_link_updates_school_person_and_account_display(): void
    {
        $service = new GuardianSchoolIdentity;
        $service->apply(DB::connection(), 'pre1', 1, ['given_names' => 'Ana Pérez Corregida', 'phone' => '555', 'email' => 'ana@example.test'], '11111111-1');
        self::assertSame('Ana Pérez Corregida', DB::table('gestion_people')->where('person_key', 'p1')->value('given_names'));
        self::assertNull(DB::table('gestion_people')->where('person_key', 'p1')->value('paternal_surname'));
        self::assertSame(['user1' => 'Ana Pérez Corregida'], $service->namesForAccounts(DB::connection(), ['user1', 'other']));
        $service->apply(DB::connection(), 'other', 1, ['given_names' => 'No debe cambiar'], null);
        self::assertSame('Ana Pérez Corregida', DB::table('gestion_people')->where('person_key', 'p1')->value('given_names'));
    }

    public function test_mismatched_or_duplicate_identity_is_rejected(): void
    {
        $service = new GuardianSchoolIdentity;
        try {
            $service->apply(DB::connection(), 'pre1', 1, ['given_names' => 'Otro'], '22222222-2');
            self::fail('Debe rechazar una identidad distinta.');
        } catch (ValidationException) {
            self::assertSame('Ana', DB::table('gestion_people')->where('person_key', 'p1')->value('given_names'));
        }
        DB::table('gestion_people')->insert(['person_key' => 'p2', 'given_names' => 'Otra persona', 'document_type' => 'rut', 'document_number' => '22222222-2']);
        $this->expectException(ValidationException::class);
        $service->apply(DB::connection(), 'pre1', 1, ['document_number' => '22.222.222-2'], '11111111-1');
    }
}
