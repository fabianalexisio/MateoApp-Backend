<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Schema;
use Tests\CatalogTestCase;

class CatalogBaselineMigrationTest extends CatalogTestCase
{
    public function test_it_refuses_to_adopt_an_unexpected_database(): void
    {
        config(['catalog.expected_database' => 'otra_base']);
        $migration = require base_path('database/migrations/2026_10_22_131438_adopt_catalog_schema_baseline.php');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('CATALOG_EXPECTED_DATABASE');

        $migration->up();
    }

    public function test_it_adopts_the_imported_schema_without_replacing_tables(): void
    {
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();

        $this->assertDatabaseHas('migrations', [
            'migration' => '2026_10_22_131438_adopt_catalog_schema_baseline',
        ]);
        self::assertTrue(Schema::hasTable('users'));
        self::assertTrue(Schema::hasTable('school_databases'));

        // Check the baseline itself: newer migrations may be deliberately irreversible.
        $migration = require base_path('database/migrations/2026_10_22_131438_adopt_catalog_schema_baseline.php');
        $migration->down();
        self::assertTrue(Schema::hasTable('users'));
        self::assertTrue(Schema::hasTable('school_databases'));
    }
}
