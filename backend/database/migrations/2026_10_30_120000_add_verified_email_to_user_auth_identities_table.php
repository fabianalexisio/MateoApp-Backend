<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Adds the provider-validated, owner-confirmed contact address in encrypted
     * form. Existing identities remain valid; their contact may be recovered
     * with the explicit maintenance command after this migration.
     */
    public function up(): void
    {
        if (Schema::hasColumn('user_auth_identities', 'email_encrypted')) {
            return;
        }

        Schema::table('user_auth_identities', function (Blueprint $table): void {
            $table->longText('email_encrypted')->nullable()->after('subject_fingerprint');
        });
    }

    public function down(): void
    {
        Schema::table('user_auth_identities', function (Blueprint $table): void {
            $table->dropColumn('email_encrypted');
        });
    }
};
