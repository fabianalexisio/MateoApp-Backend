<?php

namespace Tests;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

abstract class CatalogTestCase extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        self::assertSame('sqlite', DB::getDefaultConnection());
        self::assertSame(':memory:', DB::connection()->getDatabaseName());

        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('name', 150);
            $table->string('email', 191)->nullable()->unique();
            $table->string('username', 80)->nullable()->unique();
            $table->string('password');
            $table->timestamp('email_verified_at')->nullable();
            $table->string('status', 20)->default('active');
            $table->rememberToken();
            $table->timestamps();
        });

        Schema::create('platform_role_assignments', function (Blueprint $table): void {
            $table->foreignId('user_id');
            $table->string('role_key', 50);
            $table->foreignId('granted_by_user_id')->nullable();
            $table->timestamp('granted_at');
            $table->primary(['user_id', 'role_key']);
        });

        Schema::create('schools', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('code', 50)->unique();
            $table->string('slug', 120)->unique();
            $table->string('name', 150);
            $table->string('country_code', 2)->default('CL');
            $table->string('rbd', 20)->nullable();
            $table->string('status', 20)->default('draft');
            $table->timestamps();
        });

        Schema::create('school_institutional_profiles', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('school_id')->unique();
            $table->string('dependency', 50)->nullable();
            $table->string('maintainer_name', 160)->nullable();
            $table->string('maintainer_type', 50)->nullable();
            $table->string('maintainer_rut', 16)->nullable();
            $table->string('region_code', 32)->nullable();
            $table->string('commune', 120)->nullable();
            $table->string('address_line', 160)->nullable();
            $table->string('address_number', 30)->nullable();
            $table->string('address_complement', 160)->nullable();
            $table->string('phone', 30)->nullable();
            $table->string('contact_email', 254)->nullable();
            $table->string('website_url', 2048)->nullable();
            $table->timestamps(6);
            $table->index(['region_code', 'commune']);
        });

        Schema::create('school_memberships', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('school_id');
            $table->foreignId('user_id');
            $table->string('status', 20)->default('invited');
            $table->timestamp('joined_at')->nullable();
            $table->timestamps();
            $table->unique(['school_id', 'user_id']);
        });

        Schema::create('school_membership_roles', function (Blueprint $table): void {
            $table->foreignId('membership_id');
            $table->string('role_key', 50);
            $table->foreignId('granted_by_user_id')->nullable();
            $table->timestamp('granted_at');
            $table->primary(['membership_id', 'role_key']);
        });

        Schema::create('school_databases', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('school_id');
            $table->string('purpose', 20);
            $table->string('connection_key', 120)->unique();
            $table->string('database_name', 120)->unique();
            $table->string('status', 20)->default('pending');
            $table->string('schema_version', 80)->nullable();
            $table->timestamp('last_verified_at')->nullable();
            $table->timestamps();
            $table->unique(['school_id', 'purpose']);
        });

        Schema::create('school_database_credentials', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('school_database_id')->unique();
            $table->longText('connection_configuration');
            $table->timestamps(6);
        });

        Schema::create('platform_modules', function (Blueprint $table): void {
            $table->id();
            $table->string('module_key', 50)->unique();
            $table->string('name', 150);
            $table->string('category', 50);
            $table->text('description');
            $table->string('current_version', 50);
            $table->string('status', 20)->default('planned');
            $table->json('required_permissions');
            $table->json('configuration_schema');
            $table->string('minimum_platform_version', 50)->nullable();
            $table->timestamps(6);
        });

        Schema::create('platform_module_dependencies', function (Blueprint $table): void {
            $table->foreignId('platform_module_id');
            $table->foreignId('required_module_id');
            $table->string('min_version', 50)->nullable();
            $table->primary(['platform_module_id', 'required_module_id']);
        });

        Schema::create('user_dashboard_preferences', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->unique();
            $table->unsignedSmallInteger('schema_version')->default(1);
            $table->json('preferences');
            $table->timestamps(6);
        });

        Schema::create('user_console_assets', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id');
            $table->string('purpose', 40);
            $table->string('storage_disk', 40);
            $table->string('storage_path', 512)->unique();
            $table->string('content_type', 100);
            $table->unsignedBigInteger('byte_size');
            $table->char('sha256', 64);
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->timestamp('deleted_at', 6)->nullable();
            $table->timestamps(6);
        });

        Schema::create('user_avatar_profiles', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->unique();
            $table->string('kind', 20)->default('preset');
            $table->string('preset_key', 64)->nullable();
            $table->foreignId('console_asset_id')->nullable()->unique();
            $table->timestamps(6);
        });

        Schema::create('email_verification_challenges', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('user_id');
            $table->string('purpose', 50);
            $table->longText('recipient_email_encrypted');
            $table->char('recipient_email_fingerprint', 64);
            $table->string('code_hash');
            $table->string('status', 20);
            $table->string('delivery_status', 20);
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->unsignedTinyInteger('max_attempts')->default(5);
            $table->unsignedTinyInteger('send_count')->default(1);
            $table->timestamp('last_sent_at')->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps(6);
            $table->index(['user_id', 'purpose', 'created_at']);
        });

        Schema::create('user_auth_identities', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('user_id');
            $table->string('provider', 30);
            $table->string('issuer', 255);
            $table->longText('subject_encrypted');
            $table->char('subject_fingerprint', 64);
            $table->longText('email_encrypted')->nullable();
            $table->timestamp('linked_at');
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps(6);
            $table->unique(['provider', 'issuer', 'subject_fingerprint']);
            $table->index(['user_id', 'revoked_at']);
        });

        Schema::create('user_identity_link_attempts', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('user_id');
            $table->string('provider', 30);
            $table->char('state_hash', 64)->unique();
            $table->string('status', 20)->default('pending');
            $table->string('candidate_issuer', 255)->nullable();
            $table->longText('candidate_subject_encrypted')->nullable();
            $table->char('candidate_subject_fingerprint', 64)->nullable();
            $table->foreignId('email_verification_challenge_id')->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('returned_at')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->timestamps(6);
            $table->index(['user_id', 'status', 'created_at']);
            $table->index(['provider', 'status', 'expires_at']);
        });

        Schema::create('external_identity_login_attempts', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('provider', 30);
            $table->char('state_hash', 64)->unique();
            $table->string('status', 20)->default('pending');
            $table->foreignId('user_id')->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('authenticated_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->timestamps(6);
            $table->index(['provider', 'status', 'expires_at']);
            $table->index(['user_id', 'status', 'created_at']);
        });

        Schema::create('school_modules', function (Blueprint $table): void {
            $table->foreignId('school_id');
            $table->string('module_key', 50);
            $table->foreignId('platform_module_id')->nullable();
            $table->boolean('is_enabled')->default(false);
            $table->string('status', 20)->default('disabled');
            $table->string('installed_version', 50)->nullable();
            $table->json('configuration')->nullable();
            $table->foreignId('installed_by_user_id')->nullable();
            $table->timestamp('installed_at')->nullable();
            $table->timestamp('enabled_at')->nullable();
            $table->foreignId('enabled_by_user_id')->nullable();
            $table->timestamp('disabled_at')->nullable();
            $table->foreignId('disabled_by_user_id')->nullable();
            $table->timestamp('updated_at');
            $table->primary(['school_id', 'module_key']);
        });

        Schema::create('module_installation_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('school_id');
            $table->foreignId('platform_module_id');
            $table->foreignId('actor_user_id')->nullable();
            $table->string('action', 30);
            $table->string('previous_version', 50)->nullable();
            $table->string('current_version', 50)->nullable();
            $table->string('reason', 500)->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('occurred_at');
        });

        Schema::create('support_sessions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('actor_user_id');
            $table->foreignId('school_id');
            $table->string('access_mode', 20)->default('read');
            $table->string('reason', 500);
            $table->timestamp('started_at');
            $table->timestamp('expires_at');
            $table->timestamp('ended_at')->nullable();
        });

        Schema::create('audit_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('actor_user_id')->nullable();
            $table->foreignId('school_id')->nullable();
            $table->foreignId('support_session_id')->nullable();
            $table->string('action', 100);
            $table->string('target_type', 100)->nullable();
            $table->string('target_id', 100)->nullable();
            $table->json('metadata')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->timestamp('occurred_at');
        });
    }

    protected function platformAdmin(): User
    {
        $admin = User::factory()->create();

        DB::table('platform_role_assignments')->insert([
            'user_id' => $admin->id,
            'role_key' => 'superadmin',
            'granted_at' => now(),
        ]);

        return $admin->refresh();
    }
}
