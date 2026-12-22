<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Contacts sent through the commercial landing page. They belong to the platform, not to any company, so there is
     * no tenant_id.
     */
    public function up(): void
    {
        Schema::create('sales_contacts', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->string('email', 160);
            $table->string('phone', 30)->nullable();
            $table->string('company_name', 160)->nullable();
            $table->string('message', 2000);
            // Delivery to the CRM (VetorLeads): when it arrived, or why it did not.
            $table->timestamp('crm_sent_at')->nullable();
            $table->string('crm_error', 200)->nullable();
            $table->timestamps();

            $table->index(['crm_sent_at', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_contacts');
    }
};
