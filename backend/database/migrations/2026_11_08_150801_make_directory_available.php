<?php

use App\CatalogAudit;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function (): void {
            $directory = DB::table('platform_modules')->where('module_key', 'directory')->lockForUpdate()->first();
            if ($directory === null) {
                throw new RuntimeException('El plugin Directorio no está registrado.');
            }
            if ($directory->status === 'available') {
                return;
            }
            if ($directory->status !== 'planned') {
                throw new RuntimeException('El estado del Directorio cambió; revisar antes de continuar.');
            }
            if (DB::table('school_modules')->where('module_key', 'directory')->where('is_enabled', true)->exists()) {
                throw new RuntimeException('Existen instalaciones activas de Directorio; revisar antes de continuar.');
            }

            DB::table('platform_modules')->where('id', $directory->id)->update([
                'status' => 'available', 'updated_at' => now(),
            ]);
            app(CatalogAudit::class)->record(
                action: 'platform.plugin_available',
                actorUserId: null,
                targetType: 'platform_module',
                targetId: 'directory',
                metadata: ['from' => 'planned', 'to' => 'available', 'source' => 'migration'],
            );
        });
    }

    public function down(): void
    {
        // Las instalaciones y su historial se conservan; la reversión es operativa.
    }
};
