<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * billet_release_until: access given while a billet clears, once per unpaid period (cleared when a period is paid).
     * reissues: how many times the charge of a period was issued again, so each Pix gets its own txid.
     */
    public function up(): void
    {
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->timestamp('billet_release_until')->nullable()->after('grace_ends_at');
        });

        Schema::table('billing_charges', function (Blueprint $table) {
            $table->unsignedSmallInteger('reissues')->default(0)->after('issue_attempts');
        });
    }

    public function down(): void
    {
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->dropColumn('billet_release_until');
        });

        Schema::table('billing_charges', function (Blueprint $table) {
            $table->dropColumn('reissues');
        });
    }
};
