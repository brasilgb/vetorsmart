<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The company's appointment confirmation policy takes effect. An appointment booked by the customer (site or assistant)
 * of a company that confirms its bookings waits for the team (awaiting_team_at) while it holds the time.
 *
 * Until now the policy was stored but never applied, and every company worked as "the customer confirms" (the
 * confirmation link and the reminder). The stored "manual" value was the column default, not a choice anyone saw take
 * effect, so it becomes "customer_confirmation": nothing changes for any company until it picks another policy.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('appointments', function (Blueprint $table) {
            $table->timestamp('awaiting_team_at')->nullable()->after('reminder_sent_at');
        });

        Schema::table('tenant_settings', function (Blueprint $table) {
            $table->string('confirmation_policy', 40)->default('customer_confirmation')->change();
        });

        DB::table('tenant_settings')->where('confirmation_policy', 'manual')->update(['confirmation_policy' => 'customer_confirmation']);
    }

    public function down(): void
    {
        Schema::table('tenant_settings', function (Blueprint $table) {
            $table->string('confirmation_policy', 40)->default('manual')->change();
        });

        Schema::table('appointments', function (Blueprint $table) {
            $table->dropColumn('awaiting_team_at');
        });
    }
};
