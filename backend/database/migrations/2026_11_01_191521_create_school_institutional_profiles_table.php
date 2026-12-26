<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (Schema::hasTable('school_institutional_profiles')) {
            return;
        }

        Schema::create('school_institutional_profiles', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('school_id')->unique()->constrained('schools')->restrictOnDelete()->restrictOnUpdate();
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
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // This profile stores institutional data. Recover via a verified backup rather than deleting it on rollback.
    }
};
