<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Create preferences for the central MateoApp dashboard only.
     *
     * This migration operates exclusively on the Catalog database. It does not
     * open or modify a school's Gestión or LCD connection.
     */
    public function up(): void
    {
        if (Schema::hasTable('user_dashboard_preferences')) {
            return;
        }

        Schema::create('user_dashboard_preferences', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->restrictOnDelete();
            $table->unsignedSmallInteger('schema_version')->default(1);
            $table->json('preferences');
            $table->timestamps(6);
        });
    }

    /**
     * Preferences are disposable interface state, so an explicit rollback may
     * remove this table without affecting identity, schools, Gestión or LCD.
     */
    public function down(): void
    {
        Schema::dropIfExists('user_dashboard_preferences');
    }
};
