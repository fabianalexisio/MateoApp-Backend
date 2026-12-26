<?php

use App\PlatformModuleRegistry;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('platform_modules')) {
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
                $table->index(['status', 'category']);
            });
        }

        if (! Schema::hasTable('platform_module_dependencies')) {
            Schema::create('platform_module_dependencies', function (Blueprint $table): void {
                $table->foreignId('platform_module_id')->constrained('platform_modules')->restrictOnDelete();
                $table->foreignId('required_module_id')->constrained('platform_modules')->restrictOnDelete();
                $table->string('min_version', 50)->nullable();
                $table->primary(['platform_module_id', 'required_module_id']);
            });
        }

        if (! Schema::hasColumn('school_modules', 'platform_module_id')) {
            Schema::table('school_modules', function (Blueprint $table): void {
                $table->foreignId('platform_module_id')->nullable()->after('module_key')->constrained('platform_modules')->restrictOnDelete();
                $table->string('status', 20)->default('disabled')->after('is_enabled');
                $table->string('installed_version', 50)->nullable()->after('status');
                $table->json('configuration')->nullable()->after('installed_version');
                $table->foreignId('installed_by_user_id')->nullable()->after('configuration')->constrained('users')->restrictOnDelete();
                $table->timestamp('installed_at')->nullable()->after('installed_by_user_id');
                $table->foreignId('enabled_by_user_id')->nullable()->after('enabled_at')->constrained('users')->restrictOnDelete();
                $table->timestamp('disabled_at')->nullable()->after('enabled_by_user_id');
                $table->foreignId('disabled_by_user_id')->nullable()->after('disabled_at')->constrained('users')->restrictOnDelete();
            });
        }

        if (! Schema::hasTable('module_installation_events')) {
            Schema::create('module_installation_events', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('school_id')->constrained('schools')->restrictOnDelete();
                $table->foreignId('platform_module_id')->constrained('platform_modules')->restrictOnDelete();
                $table->foreignId('actor_user_id')->nullable()->constrained('users')->restrictOnDelete();
                $table->string('action', 30);
                $table->string('previous_version', 50)->nullable();
                $table->string('current_version', 50)->nullable();
                $table->string('reason', 500)->nullable();
                $table->json('metadata')->nullable();
                $table->timestamp('occurred_at', 6);
                $table->index(['school_id', 'occurred_at']);
                $table->index(['platform_module_id', 'occurred_at']);
            });
        }

        $registry = app(PlatformModuleRegistry::class);
        $timestamp = now();

        foreach ($registry->initialModules() as $module) {
            DB::table('platform_modules')->insertOrIgnore([
                array_merge($module, [
                    'required_permissions' => json_encode($module['required_permissions'], JSON_THROW_ON_ERROR),
                    'configuration_schema' => json_encode($module['configuration_schema'], JSON_THROW_ON_ERROR),
                    'created_at' => $timestamp,
                    'updated_at' => $timestamp,
                ]),
            ]);
        }

        $moduleIds = DB::table('platform_modules')->pluck('id', 'module_key');

        foreach ($registry->initialDependencies() as $dependency) {
            DB::table('platform_module_dependencies')->updateOrInsert([
                'platform_module_id' => $moduleIds[$dependency['module_key']],
                'required_module_id' => $moduleIds[$dependency['required_module_key']],
            ], ['min_version' => $dependency['min_version']]);
        }

        DB::table('school_modules')
            ->whereNull('platform_module_id')
            ->orderBy('school_id')
            ->orderBy('module_key')
            ->get(['school_id', 'module_key', 'is_enabled', 'enabled_at', 'updated_at'])
            ->each(function (object $installation) use ($moduleIds): void {
                $moduleId = $moduleIds[$installation->module_key] ?? null;

                if ($moduleId === null) {
                    return;
                }

                DB::table('school_modules')
                    ->where('school_id', $installation->school_id)
                    ->where('module_key', $installation->module_key)
                    ->update([
                        'platform_module_id' => $moduleId,
                        'status' => $installation->is_enabled ? 'enabled' : 'disabled',
                        'installed_version' => DB::table('platform_modules')->where('id', $moduleId)->value('current_version'),
                        'installed_at' => $installation->enabled_at ?? $installation->updated_at,
                    ]);
            });
    }

    public function down(): void
    {
        // La reversión se realiza restaurando el respaldo previo: no se eliminan instalaciones ni auditoría.
    }
};
