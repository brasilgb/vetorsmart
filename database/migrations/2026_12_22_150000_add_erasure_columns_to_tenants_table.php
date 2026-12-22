<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Erasure of cancelled companies: when the owners were warned, when the data was erased, and the document kept with the
 * billing history. The document leaves its unique column, so the same company can register again later.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->timestamp('erasure_notified_at')->nullable()->after('timezone');
            $table->timestamp('data_erased_at')->nullable()->after('erasure_notified_at');
            $table->string('retained_document', 32)->nullable()->after('data_erased_at');
        });
    }

    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->dropColumn(['erasure_notified_at', 'data_erased_at', 'retained_document']);
        });
    }
};
