<?php

namespace Tests\Feature;

use App\Models\School;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\CatalogTestCase;

class CatalogAuthenticationTest extends CatalogTestCase
{
    public function test_guardian_can_authenticate_without_email_using_global_username(): void
    {
        $user = User::factory()->create(['email' => null, 'username' => 'maria.ejemplo', 'status' => 'active']);

        $this->postJson('/api/v1/catalog/login', [
            'email' => 'Maria.Ejemplo', 'password' => 'password',
        ])->assertOk()->assertJsonPath('data.uuid', $user->uuid)
            ->assertJsonPath('data.username', 'maria.ejemplo')->assertJsonPath('data.email', null)
            ->assertSessionHas('password_hash_web');
    }

    public function test_disabled_username_account_cannot_authenticate(): void
    {
        User::factory()->create(['email' => null, 'username' => 'maria.ejemplo', 'status' => 'disabled']);
        $this->postJson('/api/v1/catalog/login', [
            'email' => 'maria.ejemplo', 'password' => 'password',
        ])->assertUnprocessable();
    }

    public function test_password_change_invalidates_session_from_initial_login(): void
    {
        $user = User::factory()->create(['email' => null, 'username' => 'persona.ejemplo', 'status' => 'active']);
        $this->postJson('/api/v1/catalog/login', ['email' => 'persona.ejemplo', 'password' => 'password'])->assertOk()->assertSessionHas('password_hash_web');
        DB::table('users')->where('id', $user->id)->update(['password' => Hash::make('NewPasswordExample14!')]);
        Auth::forgetGuards();
        $this->getJson('/api/v1/catalog/me')->assertUnauthorized();
    }

    public function test_authenticated_guardian_sees_only_active_authorized_schools(): void
    {
        $user = User::factory()->create(['email' => null, 'username' => 'maria.ejemplo', 'status' => 'active']);
        $first = School::factory()->create(['status' => 'active']);
        $second = School::factory()->create(['status' => 'active']);
        $other = School::factory()->create(['status' => 'active']);
        foreach ([$first, $second] as $school) {
            $membership = DB::table('school_memberships')->insertGetId(['school_id' => $school->id, 'user_id' => $user->id, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
            DB::table('school_membership_roles')->insert(['membership_id' => $membership, 'role_key' => 'guardian', 'granted_at' => now()]);
        }
        $this->postJson('/api/v1/catalog/login', ['email' => 'maria.ejemplo', 'password' => 'password'])->assertOk();
        $this->getJson('/api/v1/catalog/me/schools')->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonFragment(['uuid' => $first->uuid])->assertJsonFragment(['uuid' => $second->uuid])
            ->assertJsonMissing(['uuid' => $other->uuid]);
        DB::table('school_memberships')->where('school_id', $second->id)->where('user_id', $user->id)->update(['status' => 'suspended']);
        $this->getJson('/api/v1/catalog/me/schools')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonMissing(['uuid' => $second->uuid]);
    }

    public function test_global_username_cannot_be_reused_by_another_account(): void
    {
        User::factory()->create(['email' => null, 'username' => 'persona.ejemplo']);
        $this->expectException(QueryException::class);
        User::factory()->create(['email' => null, 'username' => 'persona.ejemplo']);
    }

    public function test_unauthenticated_api_request_without_json_accept_returns_unauthorized(): void
    {
        $this->get('/api/v1/catalog/me')
            ->assertUnauthorized()
            ->assertHeader('Content-Type', 'application/json');
    }

    public function test_an_active_user_can_log_in_and_log_out(): void
    {
        $user = $this->platformAdmin();

        $this->postJson('/api/v1/catalog/login', [
            'email' => $user->email,
            'password' => 'password',
        ])->assertOk()->assertJsonPath('data.uuid', $user->uuid);

        $this->getJson('/api/v1/catalog/me')->assertOk()
            ->assertJsonPath('data.is_platform_superadmin', true)
            ->assertDontSee('password');

        $this->postJson('/api/v1/catalog/logout')->assertOk();
        $this->getJson('/api/v1/catalog/me')->assertUnauthorized();
        $this->assertDatabaseHas('audit_events', ['action' => 'auth.login', 'actor_user_id' => $user->id]);
    }

    public function test_disabled_and_invalid_credentials_are_rejected(): void
    {
        $user = User::factory()->create(['status' => 'disabled']);

        $this->postJson('/api/v1/catalog/login', [
            'email' => $user->email,
            'password' => 'password',
        ])->assertUnprocessable();

        $this->postJson('/api/v1/catalog/login', [
            'email' => $user->email,
            'password' => 'wrong-password',
        ])->assertUnprocessable();
    }

    public function test_login_rate_limit_blocks_repeated_attempts(): void
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson('/api/v1/catalog/login', [
                'email' => 'sin-cuenta@example.test',
                'password' => 'password-incorrecta',
            ])->assertUnprocessable();
        }

        $this->postJson('/api/v1/catalog/login', [
            'email' => 'sin-cuenta@example.test',
            'password' => 'password-incorrecta',
        ])->assertTooManyRequests();
    }

    public function test_a_user_can_change_own_password_with_current_password(): void
    {
        $user = $this->platformAdmin();
        $this->actingAs($user);

        $this->patchJson('/api/v1/catalog/me/password', [
            'current_password' => 'bad',
            'password' => 'UnaClaveSegura2027!',
            'password_confirmation' => 'UnaClaveSegura2027!',
        ])->assertUnprocessable();

        $this->patchJson('/api/v1/catalog/me/password', [
            'current_password' => 'password',
            'password' => 'UnaClaveSegura2027!',
            'password_confirmation' => 'UnaClaveSegura2027!',
        ])->assertOk();

        $this->assertDatabaseHas('audit_events', ['action' => 'user.password_changed', 'actor_user_id' => $user->id]);
        self::assertNotSame('UnaClaveSegura2027!', DB::table('users')->where('id', $user->id)->value('password'));
    }

    public function test_a_disabled_user_cannot_change_password_from_an_existing_session(): void
    {
        $user = User::factory()->create(['status' => 'disabled']);
        $this->actingAs($user);

        $this->patchJson('/api/v1/catalog/me/password', [
            'current_password' => 'password',
            'password' => 'UnaClaveSegura2027!',
            'password_confirmation' => 'UnaClaveSegura2027!',
        ])->assertForbidden();

        self::assertTrue(Hash::check('password', $user->refresh()->password));
    }
}
