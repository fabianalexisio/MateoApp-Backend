<?php

namespace Tests\Feature;

use App\Models\School;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\CatalogTestCase;

class CatalogAuthorizationTest extends CatalogTestCase
{
    public function test_catalog_administration_denies_guests_and_non_admin_users(): void
    {
        $this->getJson('/api/v1/catalog/schools')->assertUnauthorized();

        $user = User::factory()->create();
        $this->actingAs($user)->getJson('/api/v1/catalog/schools')->assertForbidden();

        self::assertSame(0, DB::table('audit_events')->count());
    }

    public function test_disabling_an_admin_immediately_denies_catalog_access(): void
    {
        $admin = $this->platformAdmin();
        $admin->status = 'disabled';
        $admin->save();

        $this->actingAs($admin)->getJson('/api/v1/catalog/schools')->assertForbidden();
    }

    public function test_school_membership_does_not_grant_platform_administration(): void
    {
        $user = User::factory()->create();
        $school = School::factory()->create();
        DB::table('school_memberships')->insert([
            'school_id' => $school->id,
            'user_id' => $user->id,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($user)
            ->getJson("/api/v1/catalog/schools/{$school->uuid}/configuration")
            ->assertForbidden();
    }

    public function test_the_last_superadmin_cannot_be_disabled(): void
    {
        $admin = $this->platformAdmin();

        $this->actingAs($admin)
            ->patchJson("/api/v1/catalog/users/{$admin->uuid}/status", ['status' => 'disabled'])
            ->assertUnprocessable();

        $this->assertDatabaseHas('users', ['id' => $admin->id, 'status' => 'active']);
    }
}
