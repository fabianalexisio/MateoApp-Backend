<?php

namespace App\Console\Commands;

use App\CatalogSchema;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

#[Signature('catalog:verify {--expected-database= : Nombre exacto de la BD Catálogo que se espera consultar}')]
#[Description('Comprueba, sin modificar datos, las tablas y columnas esenciales del Catálogo')]
class VerifyCatalogSchema extends Command
{
    public function handle(CatalogSchema $catalogSchema): int
    {
        $expectedDatabase = $this->option('expected-database');

        if (! is_string($expectedDatabase) || $expectedDatabase === '') {
            $this->error('Indique --expected-database con el nombre exacto de la BD Catálogo.');

            return self::FAILURE;
        }

        try {
            $connection = DB::connection();
            $actualDatabase = $connection->getDatabaseName();

            if ($actualDatabase !== $expectedDatabase) {
                $this->error('La conexión configurada no apunta a la BD esperada. No se consultó el esquema.');

                return self::FAILURE;
            }

            $problems = $catalogSchema->problems();

            if ($problems !== []) {
                foreach ($problems as $problem) {
                    $this->error($problem);
                }

                return self::FAILURE;
            }

            $this->info('Estructura básica del Catálogo verificada: 13 tablas esenciales, plugins internos y unicidad de BD escolar. No se modificaron datos.');

            return self::SUCCESS;
        } catch (Throwable) {
            $this->error('No se pudo consultar la BD Catálogo. Revise la configuración y el acceso sin compartir credenciales.');

            return self::FAILURE;
        }
    }
}
