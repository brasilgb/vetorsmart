<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Field app: a professional may sign in (one login per professional in each company), and each appointment keeps the
 * check-in and the check-out sent from the professional's phone.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('professionals', function (Blueprint $table) {
            $table->foreignId('user_id')->nullable()->after('tenant_id')->constrained('users')->nullOnDelete();
            $table->unique(['tenant_id', 'user_id']);
        });

        Schema::create('field_checks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants');
            $table->foreignId('appointment_id')->constrained('appointments')->cascadeOnDelete();
            $table->unsignedBigInteger('professional_id');
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            // Identifier created on the phone: a record sent twice is stored once.
            $table->uuid('client_uuid');
            $table->string('type', 20);
            $table->string('outcome', 20)->nullable();
            $table->text('note')->nullable();
            // When it happened, already corrected by the difference between the phone's clock and the server's.
            $table->dateTime('occurred_at');
            $table->decimal('latitude', 9, 6)->nullable();
            $table->decimal('longitude', 9, 6)->nullable();
            $table->unsignedInteger('accuracy_meters')->nullable();
            // Why the record did not move the request (cancelled meanwhile, for example); null when nothing was refused.
            $table->string('conflict', 500)->nullable();
            // created_at is when the server received it, which can be hours after occurred_at.
            $table->timestamps();

            $table->unique(['tenant_id', 'client_uuid']);
            $table->unique(['appointment_id', 'type']);
            $table->foreign(['tenant_id', 'professional_id'])->references(['tenant_id', 'id'])->on('professionals');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('field_checks');

        Schema::table('professionals', function (Blueprint $table) {
            // The foreign key before the column; tenant_id keeps its other indexes for its own foreign key.
            $table->dropForeign(['user_id']);
            $table->dropUnique(['tenant_id', 'user_id']);
            $table->dropColumn('user_id');
        });
    }
};
