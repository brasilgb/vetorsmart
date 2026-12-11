<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An appointment is either the service itself or a technical visit to evaluate it before the quote. The findings of a
 * visit are what the professional saw on site, the base of the quote.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('appointments', function (Blueprint $table) {
            $table->string('kind', 20)->default('service')->after('status');
            $table->text('visit_findings')->nullable()->after('reminder_sent_at');
        });
    }

    public function down(): void
    {
        Schema::table('appointments', function (Blueprint $table) {
            $table->dropColumn(['kind', 'visit_findings']);
        });
    }
};
