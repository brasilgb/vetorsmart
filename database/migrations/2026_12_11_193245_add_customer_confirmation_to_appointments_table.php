<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Customer side of an appointment: when the customer confirmed it through the signed link, and when the reminder
     * e-mail was claimed for sending. Both go back to null when the appointment moves to another time. The index serves
     * the reminder run, which reads active appointments by start across every company.
     */
    public function up(): void
    {
        Schema::table('appointments', function (Blueprint $table) {
            $table->timestamp('customer_confirmed_at')->nullable()->after('cancelled_by_user_id');
            $table->timestamp('reminder_sent_at')->nullable()->after('customer_confirmed_at');
            $table->index(['status', 'starts_at'], 'appointments_status_starts_at_index');
        });
    }

    public function down(): void
    {
        Schema::table('appointments', function (Blueprint $table) {
            $table->dropIndex('appointments_status_starts_at_index');
            $table->dropColumn(['customer_confirmed_at', 'reminder_sent_at']);
        });
    }
};
