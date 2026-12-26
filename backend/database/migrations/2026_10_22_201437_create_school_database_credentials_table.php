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
        if (Schema::hasTable('school_database_credentials')) {
            return;
        }

        Schema::create('school_database_credentials', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('school_database_id')->unique()->constrained()->restrictOnDelete();
            $table->longText('connection_configuration');
            $table->timestamps(6);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Never remove encrypted connection material during a generic rollback.
        // A credential retirement requires an explicit, audited procedure.
    }
};
