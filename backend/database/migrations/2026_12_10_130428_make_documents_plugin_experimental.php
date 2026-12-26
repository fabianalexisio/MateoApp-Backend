<?php

use App\CatalogAudit;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function (): void {
            $plugin = DB::table('platform_modules')->where('module_key', 'documents')->lockForUpdate()->first();
            $directory = DB::table('platform_modules')->where('module_key', 'directory')->first();
            if ($plugin === null || $directory === null || $directory->status !== 'available') {
                throw new RuntimeException('Documentos o su dependencia Directorio no están disponibles en el catálogo.');
            }
            if (! DB::table('platform_module_dependencies')->where('platform_module_id', $plugin->id)->where('required_module_id', $directory->id)->exists()) {
                throw new RuntimeException('Falta la dependencia de Documentos hacia Directorio.');
            }
            if ($plugin->status === 'experimental' || $plugin->status === 'available') {
                return;
            }
            if ($plugin->status !== 'planned' || DB::table('school_modules')->where('module_key', 'documents')->where('is_enabled', true)->exists()) {
                throw new RuntimeException('El estado o las instalaciones de Documentos requieren revisión.');
            }
            DB::table('platform_modules')->where('id', $plugin->id)->update(['status' => 'experimental', 'updated_at' => now()]);
            app(CatalogAudit::class)->record(
                action: 'platform.plugin_experimental', actorUserId: null, targetType: 'platform_module', targetId: 'documents',
                metadata: ['from' => 'planned', 'to' => 'experimental', 'source' => 'migration'],
            );
        });
    }

    public function down(): void
    {
        // Las instalaciones y su historial se conservan; la reversión es operativa.
    }
};
