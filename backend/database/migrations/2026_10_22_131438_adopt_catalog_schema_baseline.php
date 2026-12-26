<?php

use App\CatalogSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $expectedDatabase = config('catalog.expected_database');

        if (! is_string($expectedDatabase) || $expectedDatabase === '' || DB::connection()->getDatabaseName() !== $expectedDatabase) {
            throw new RuntimeException('La BD configurada no coincide con CATALOG_EXPECTED_DATABASE.');
        }

        $problems = app(CatalogSchema::class)->problems();

        if ($problems !== []) {
            throw new RuntimeException('No se puede adoptar el Catálogo: '.implode(' ', $problems));
        }
    }

    public function down(): void
    {
        // La línea base nunca elimina las tablas importadas.
    }
};
