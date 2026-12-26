<?php

namespace Tests\Unit;

use App\Enrollment\PreEnrollmentGuardianResolution;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class PreEnrollmentGuardianResolutionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        self::assertSame(':memory:', DB::connection()->getDatabaseName());
        Schema::create('gestion_people', fn (Blueprint $t) => [$t->string('person_key'), $t->string('document_type')->nullable(), $t->string('document_number')->nullable()]);
        Schema::create('gestion_guardians', fn (Blueprint $t) => [$t->string('guardian_key'), $t->string('person_key')]);
        Schema::create('gestion_guardian_account_links', fn (Blueprint $t) => [$t->string('guardian_account_link_key'), $t->string('guardian_key'), $t->string('status'), $t->timestamp('revoked_at')->nullable()]);
        Schema::create('gestion_pre_guardian_links', fn (Blueprint $t) => [$t->string('pre_enrollment_key'), $t->integer('revision_number'), $t->string('guardian_account_link_key'), $t->string('status'), $t->timestamp('revoked_at')->nullable()]);
    }

    public function test_verified_account_is_reused_without_a_document_and_never_confused_with_student(): void
    {
        DB::table('gestion_people')->insert(['person_key' => 'guardian']);
        DB::table('gestion_guardians')->insert(['guardian_key' => 'g', 'person_key' => 'guardian']);
        DB::table('gestion_guardian_account_links')->insert(['guardian_account_link_key' => 'account', 'guardian_key' => 'g', 'status' => 'active']);
        DB::table('gestion_pre_guardian_links')->insert(['pre_enrollment_key' => 'pre', 'revision_number' => 1, 'guardian_account_link_key' => 'account', 'status' => 'active']);
        $resolver = new PreEnrollmentGuardianResolution;
        self::assertSame('guardian', $resolver->resolve(DB::connection(), 'pre', 1, ['is_primary_contact' => true], 'student'));
        try {
            $resolver->resolve(DB::connection(), 'pre', 1, ['is_primary_contact' => true], 'guardian');
            self::fail('Identidad de estudiante');
        } catch (ValidationException) {
        }
    }

    public function test_unique_valid_run_reuses_person_but_rejects_ambiguous_or_student_identity(): void
    {
        DB::table('gestion_people')->insert(['person_key' => 'guardian', 'document_type' => 'rut', 'document_number' => '12.345.678-5']);
        $resolver = new PreEnrollmentGuardianResolution;
        self::assertSame('guardian', $resolver->resolve(DB::connection(), 'pre', 1, ['document_number' => '12345678-5'], 'student'));
        self::assertSame('guardian', $resolver->resolve(DB::connection(), 'pre', 1, ['document_number' => '12345678-5', 'existing_person_key' => 'guardian', 'existing_person_review' => str_repeat('a', 64)], 'student'));
        self::assertNull($resolver->resolve(DB::connection(), 'pre', 1, ['given_names' => 'Apoderado sin RUN'], 'student'));
        try {
            $resolver->resolve(DB::connection(), 'pre', 1, ['document_number' => '12345678-5'], 'guardian');
            self::fail('Misma persona');
        } catch (ValidationException) {
        }
        DB::table('gestion_people')->insert(['person_key' => 'duplicate', 'document_type' => 'rut', 'document_number' => '12345678-5']);
        try {
            $resolver->resolve(DB::connection(), 'pre', 1, ['document_number' => '12345678-5'], 'student');
            self::fail('RUN duplicado');
        } catch (ValidationException) {
        }
    }
}
