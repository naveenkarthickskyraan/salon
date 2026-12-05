<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bookings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('salon_id')->constrained('salons')->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained('customers')->cascadeOnDelete();
            $table->string('source', 20)->default('manual');
            $table->string('status', 20)->default('confirmed');
            $table->date('booking_date');
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            $table->decimal('subtotal', 10, 2)->default(0);
            $table->decimal('discount', 10, 2)->default(0);
            $table->decimal('salon_discount_percent', 5, 2)->default(0);
            $table->decimal('salon_discount', 10, 2)->default(0);
            $table->decimal('tax', 10, 2)->default(0);
            $table->decimal('total', 10, 2)->default(0);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->dateTime('accepted_at')->nullable();
            $table->dateTime('completed_at')->nullable();
            $table->string('payment_method', 20)->nullable();
            $table->dateTime('paid_at')->nullable();
            $table->string('cancelled_by', 20)->nullable();
            $table->text('cancel_reason')->nullable();
            $table->dateTime('cancelled_at')->nullable();
            $table->text('review')->nullable();
            $table->dateTime('rated_at')->nullable();
            $table->timestamps();

            $table->index(['salon_id', 'booking_date', 'status']);
            $table->index(['customer_id', 'booking_date', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bookings');
    }
};
