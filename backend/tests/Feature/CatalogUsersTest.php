<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\CatalogTestCase;

class CatalogUsersTest extends CatalogTestCase
{
    public function test_an_admin_can_create_a_user_without_exposing_the_password(): void
    {
        $admin = $this->platformAdmin();
        $this->actingAs($admin);

        $this->postJson('/api/v1/catalog/users', [
            'name' => 'Docente de Prueba',
            'email' => 'docente@example.test',
            'password' => 'UnaClaveSegura2027!',
            'password_confirmation' => 'UnaClaveSegura2027!',
        ])->assertCreated()->assertDontSee('UnaClaveSegura2027!')->assertJsonPath('data.email', 'docente@example.test');

        $user = User::query()->where('email', 'docente@example.test')->firstOrFail();
        self::assertTrue(Hash::check('UnaClaveSegura2027!', $user->password));
        $this->assertDatabaseHas('audit_events', ['action' => 'user.created', 'actor_user_id' => $admin->id]);
    }

    public function test_granting_superadmin_requires_the_current_password(): void
    {
        $admin = $this->platformAdmin();
        $user = User::factory()->create();
        $this->actingAs($admin);

        $this->postJson("/api/v1/catalog/users/{$user->uuid}/superadmin", ['current_password' => 'incorrecta'])
            ->assertUnprocessable();

        $this->postJson("/api/v1/catalog/users/{$user->uuid}/superadmin", ['current_password' => 'password'])
            ->assertOk();

        $this->postJson("/api/v1/catalog/users/{$user->uuid}/superadmin", ['current_password' => 'password'])
            ->assertOk()->assertJsonPath('message', 'La cuenta ya tenía el permiso.');

        $this->assertDatabaseHas('platform_role_assignments', ['user_id' => $user->id, 'role_key' => 'superadmin']);
        $this->assertDatabaseHas('audit_events', ['action' => 'platform.superadmin_granted', 'actor_user_id' => $admin->id]);
        self::assertSame(1, DB::table('audit_events')->where('action', 'platform.superadmin_granted')->count());
    }

    public function test_a_non_admin_cannot_grant_itself_platform_access(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->postJson("/api/v1/catalog/users/{$user->uuid}/superadmin", ['current_password' => 'password'])
            ->assertForbidden();

        self::assertSame(0, DB::table('platform_role_assignments')->count());
    }
}
