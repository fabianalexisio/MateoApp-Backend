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
        if (Schema::hasTable('user_avatar_profiles')) {
            return;
        }

        Schema::create('user_avatar_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->restrictOnDelete();
            $table->string('kind', 20)->default('preset');
            $table->string('preset_key', 64)->nullable();
            $table->foreignId('console_asset_id')
                ->nullable()
                ->unique()
                ->constrained('user_console_assets')
                ->nullOnDelete();
            $table->timestamps(6);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('user_avatar_profiles');
    }
};
