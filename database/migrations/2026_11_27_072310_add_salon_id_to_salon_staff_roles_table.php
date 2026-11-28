
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('salon_staff_roles', function (Blueprint $table) {
            $table->unsignedBigInteger('salon_id')
                ->nullable()
                ->after('id');
        });
    }

    public function down(): void
    {
        Schema::table('salon_staff_roles', function (Blueprint $table) {
            $table->dropColumn('salon_id');
        });
    }
};
