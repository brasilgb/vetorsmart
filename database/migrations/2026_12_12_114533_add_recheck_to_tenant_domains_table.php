<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Verified custom domains are checked again every day (domains:recheck): when the TXT record is gone for a few checks
 * in a row, the domain stops serving the site.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenant_domains', function (Blueprint $table) {
            $table->timestamp('last_checked_at')->nullable()->after('verified_at');
            $table->unsignedTinyInteger('check_failures')->default(0)->after('last_checked_at');
        });
    }

    public function down(): void
    {
        Schema::table('tenant_domains', function (Blueprint $table) {
            $table->dropColumn(['last_checked_at', 'check_failures']);
        });
    }
};
