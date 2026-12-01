<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->string('country_code', 6)->default('+91');
            $table->string('mobile', 15);
            $table->timestamp('mobile_verified_at')->nullable();

            // profile (filled later, not part of sign up)
            $table->string('email')->nullable();
            $table->string('gender', 10)->nullable();
            $table->date('birthday')->nullable();
            $table->string('photo')->nullable();

            // login code (hashed)
            $table->string('otp')->nullable();
            $table->timestamp('otp_expires_at')->nullable();
            $table->unsignedTinyInteger('otp_attempts')->default(0);

            $table->string('device_id')->nullable();
            $table->string('device_token')->nullable();
            $table->string('device_type', 20)->nullable();
            $table->string('app_version', 20)->nullable();

            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['country_code', 'mobile']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customers');
    }
};
