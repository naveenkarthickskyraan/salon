<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('booking_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('booking_id')->constrained('bookings')->cascadeOnDelete();
            $table->foreignId('salon_service_id')->nullable()->constrained('salon_services')->nullOnDelete();
            $table->foreignId('salon_staff_id')->nullable()->constrained('salon_staff')->nullOnDelete();
            $table->foreignId('requested_staff_id')->nullable()->constrained('salon_staff')->nullOnDelete();
            $table->string('service_name', 120);
            $table->string('for_whom', 10);
            $table->unsignedSmallInteger('duration_minutes');
            $table->decimal('price', 10, 2);
            $table->decimal('discount', 10, 2)->default(0);
            $table->foreignId('offer_id')->nullable()->constrained('offers')->nullOnDelete();
            $table->string('offer_label', 100)->nullable();
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            $table->unsignedTinyInteger('rating')->nullable();
            $table->timestamps();

            $table->index(['salon_staff_id', 'starts_at', 'ends_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('booking_items');
    }
};
