<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Quotes of a service request and their items.
     *
     * - quotes: one row per quote, numbered per company (unique), always tied to a request of the same company (composite
     *   foreign key). Amounts are integer cents. The customer's decision keeps its moment, its reason and the address it
     *   came from, as a record of the approval.
     * - quote_items: the lines of a quote, frozen once the quote is sent. A line may name a service of the same company
     *   (composite foreign key) or be free text.
     */
    public function up(): void
    {
        Schema::create('quotes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants');
            $table->unsignedBigInteger('service_request_id');
            $table->unsignedInteger('number');
            $table->string('status', 20)->default('draft');
            $table->unsignedBigInteger('subtotal_cents')->default(0);
            $table->unsignedBigInteger('discount_cents')->default(0);
            $table->unsignedBigInteger('total_cents')->default(0);
            $table->date('valid_until');
            $table->text('notes')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->foreignId('sent_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->foreignId('decided_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('decision_reason', 500)->nullable();
            $table->string('decision_ip', 45)->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'number']);
            $table->index(['tenant_id', 'service_request_id']);
            $table->index(['tenant_id', 'status']);
            $table->foreign(['tenant_id', 'service_request_id'])->references(['tenant_id', 'id'])->on('service_requests')->cascadeOnDelete();
        });

        Schema::create('quote_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants');
            $table->unsignedBigInteger('quote_id');
            $table->unsignedBigInteger('service_id')->nullable();
            $table->string('description', 255);
            $table->decimal('quantity', 10, 2);
            $table->unsignedBigInteger('unit_price_cents');
            $table->unsignedBigInteger('total_cents');
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();

            $table->index(['tenant_id', 'quote_id']);
            $table->foreign(['tenant_id', 'quote_id'])->references(['tenant_id', 'id'])->on('quotes')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'service_id'])->references(['tenant_id', 'id'])->on('services');
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE quotes ADD CONSTRAINT quotes_total_check CHECK (discount_cents <= subtotal_cents AND total_cents = subtotal_cents - discount_cents)');
            DB::statement('ALTER TABLE quote_items ADD CONSTRAINT quote_items_quantity_positive CHECK (quantity > 0)');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('quote_items');
        Schema::dropIfExists('quotes');
    }
};
