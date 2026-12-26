<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Reserve private metadata for per-user console assets.
     *
     * Asset bytes remain on a non-public Laravel disk. This table contains no
     * image payload and belongs only to the Catalog database.
     */
    public function up(): void
    {
        if (Schema::hasTable('user_console_assets')) {
            return;
        }

        Schema::create('user_console_assets', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('purpose', 40);
            $table->string('storage_disk', 40);
            $table->string('storage_path', 512)->unique();
            $table->string('content_type', 100);
            $table->unsignedBigInteger('byte_size');
            $table->char('sha256', 64);
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->timestamp('deleted_at', 6)->nullable();
            $table->timestamps(6);

            $table->index(['user_id', 'purpose', 'deleted_at']);
        });
    }

    /**
     * No file is stored in this table. The later asset-retirement workflow is
     * responsible for deleting private files before this metadata is removed.
     */
    public function down(): void
    {
        Schema::dropIfExists('user_console_assets');
    }
};
