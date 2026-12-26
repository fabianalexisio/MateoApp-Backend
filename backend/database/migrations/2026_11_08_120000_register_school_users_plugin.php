<?php

use App\PlatformModuleRegistry;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $module = collect(app(PlatformModuleRegistry::class)->initialModules())->firstWhere('module_key', 'school-users');
        $directoryId = DB::table('platform_modules')->where('module_key', 'directory')->value('id');
        if ($module === null || $directoryId === null) {
            throw new RuntimeException('El catálogo requiere el plugin Directorio escolar antes de registrar Usuarios y accesos.');
        }
        $timestamp = now();
        DB::table('platform_modules')->insertOrIgnore([array_merge($module, [
            'required_permissions' => json_encode($module['required_permissions'], JSON_THROW_ON_ERROR),
            'configuration_schema' => json_encode($module['configuration_schema'], JSON_THROW_ON_ERROR),
            'created_at' => $timestamp,
            'updated_at' => $timestamp,
        ])]);
        $usersId = DB::table('platform_modules')->where('module_key', 'school-users')->value('id');
        DB::table('platform_module_dependencies')->insertOrIgnore([
            'platform_module_id' => $usersId,
            'required_module_id' => $directoryId,
            'min_version' => null,
        ]);
    }

    public function down(): void
    {
        // Conservar catálogo, instalaciones y trazabilidad. La reversión es operativa.
    }
};
