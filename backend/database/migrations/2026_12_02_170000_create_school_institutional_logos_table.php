<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('school_institutional_logos', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('school_id')->constrained('schools');
            $table->uuid('asset_uuid')->unique();
            $table->string('storage_path');
            $table->string('content_type', 40);
            $table->unsignedInteger('byte_size');
            $table->unsignedInteger('width');
            $table->unsignedInteger('height');
            $table->char('sha256', 64);
            $table->foreignId('uploaded_by')->constrained('users');
            $table->timestamp('created_at');
            $table->index(['school_id', 'id']);
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Conserva el historial de logos; la reversión es operativa.');
    }
};
