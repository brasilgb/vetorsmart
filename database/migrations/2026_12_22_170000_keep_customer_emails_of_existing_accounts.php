<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Customer e-mails now wait for an owner to confirm the address. Accounts created before this release get the same
 * mark as the earlier ones (email_verification_legacy_at), so no company that already works stops writing to its
 * customers. The mark is not a confirmation: email_verified_at is never written here.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('users')
            ->whereNull('email_verified_at')
            ->whereNull('email_verification_legacy_at')
            ->update(['email_verification_legacy_at' => now()]);
    }

    /**
     * Nothing to undo: the previous version ignores the mark.
     */
    public function down(): void {}
};
