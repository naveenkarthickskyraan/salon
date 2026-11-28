<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('salon_staff_service', function (Blueprint $table) {
            $table->id();
            $table->foreignId('salon_staff_id')->constrained('salon_staff')->cascadeOnDelete();
            $table->foreignId('salon_service_id')->constrained('salon_services')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['salon_staff_id', 'salon_service_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('salon_staff_service');
    }
};
