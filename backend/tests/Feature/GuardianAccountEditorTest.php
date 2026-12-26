<?php

namespace Tests\Feature;

use App\CatalogAudit;
use App\Enrollment\GuardianAccountEditor;
use App\Models\School;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\CatalogTestCase;

class GuardianAccountEditorTest extends CatalogTestCase
{
    private function account(): array
    {
        $school = School::factory()->create(['status' => 'active']);
        $actor = User::factory()->create();
        $user = User::factory()->create(['email' => null, 'email_verified_at' => null, 'username' => 'persona.ejemplo']);
        $membership = DB::table('school_memberships')->insertGetId(['school_id' => $school->id, 'user_id' => $user->id, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('school_membership_roles')->insert(['membership_id' => $membership, 'role_key' => 'guardian', 'granted_at' => now()]);

        return [$school, $actor, $user, $membership];
    }

    public function test_updates_credentials_and_invalidates_sessions_with_audit(): void
    {
        [$school, $actor, $user] = $this->account();
        Schema::create('sessions', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->unsignedBigInteger('user_id')->nullable();
        });
        DB::table('sessions')->insert([['id' => 'old', 'user_id' => $user->id], ['id' => 'other', 'user_id' => $actor->id]]);
        config(['session.driver' => 'database', 'session.connection' => null]);
        app(GuardianAccountEditor::class)->update($school->id, $user->uuid, $actor->id, ['username' => 'NUEVO.USUARIO', 'password' => 'ExamplePassword14!'], null);
        $user->refresh();
        self::assertSame('nuevo.usuario', $user->username);
        self::assertTrue(Hash::check('ExamplePassword14!', $user->password));
        self::assertSame(['other'], DB::table('sessions')->pluck('id')->all());
        self::assertSame(1, DB::table('audit_events')->where('action', 'guardian.account_updated')->count());
    }

    public function test_refuses_shared_privileged_or_personally_verified_accounts(): void
    {
        [$school, $actor, $user, $membership] = $this->account();
        $editor = app(GuardianAccountEditor::class);
        $other = School::factory()->create(['status' => 'active']);
        DB::table('school_memberships')->insert(['school_id' => $other->id, 'user_id' => $user->id, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        try {
            $editor->update($school->id, $user->uuid, $actor->id, ['username' => 'cambio'], null);
            self::fail('Cuenta compartida modificada.');
        } catch (ValidationException) {
        }
        DB::table('school_memberships')->where('school_id', $other->id)->delete();
        DB::table('school_membership_roles')->insert(['membership_id' => $membership, 'role_key' => 'teacher', 'granted_at' => now()]);
        try {
            $editor->update($school->id, $user->uuid, $actor->id, ['username' => 'cambio'], null);
            self::fail('Cuenta privilegiada modificada.');
        } catch (ValidationException) {
        }
        DB::table('school_membership_roles')->where('membership_id', $membership)->where('role_key', 'teacher')->delete();
        DB::table('users')->where('id', $user->id)->update(['email_verified_at' => now()]);
        try {
            $editor->update($school->id, $user->uuid, $actor->id, ['username' => 'cambio'], null);
            self::fail('Cuenta personal modificada.');
        } catch (ValidationException) {
        }
        self::assertSame('persona.ejemplo', $user->fresh()->username);
        self::assertSame(0, DB::table('audit_events')->where('action', 'guardian.account_updated')->count());
    }

    public function test_duplicate_username_and_unsupported_session_driver_are_rejected(): void
    {
        [$school, $actor, $user] = $this->account();
        User::factory()->create(['username' => 'ocupado']);
        try {
            app(GuardianAccountEditor::class)->update($school->id, $user->uuid, $actor->id, ['username' => 'OCUPADO'], null);
            self::fail('Usuario duplicado.');
        } catch (ValidationException) {
        }
        config(['session.driver' => 'file']);
        try {
            app(GuardianAccountEditor::class)->update($school->id, $user->uuid, $actor->id, ['password' => 'ExamplePassword14!'], null);
            self::fail('Cambio sin revocación de sesiones.');
        } catch (ValidationException) {
        }
        self::assertSame('persona.ejemplo', $user->fresh()->username);
        self::assertSame(0, DB::table('audit_events')->where('action', 'guardian.account_updated')->count());
    }

    public function test_file_sessions_are_rejected_for_preexisting_accounts_but_allowed_for_new_provisioned_accounts(): void
    {
        [$school, $actor, $user] = $this->account();
        config(['session.driver' => 'file']);
        try {
            app(GuardianAccountEditor::class)->update($school->id, $user->uuid, $actor->id, ['password' => 'ExamplePassword14!'], null);
            self::fail('No se conocen las sesiones de una cuenta anterior.');
        } catch (ValidationException) {
            self::assertFalse(Hash::check('ExamplePassword14!', $user->fresh()->password));
        }
        app(CatalogAudit::class)->record('guardian.account_provisioning_completed', $actor->id, $school->id, 'user', $user->uuid);
        app(GuardianAccountEditor::class)->update($school->id, $user->uuid, $actor->id, ['password' => 'ExamplePassword14!'], null);
        self::assertTrue(Hash::check('ExamplePassword14!', $user->fresh()->password));
    }
}
