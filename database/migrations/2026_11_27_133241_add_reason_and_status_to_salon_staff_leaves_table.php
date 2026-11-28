
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('salon_staff_leaves', function (Blueprint $table) {
            $table->foreignId('reason_id')
                ->nullable()
                ->after('salon_staff_id')
                ->constrained('staff_inactive_reasons')
                ->nullOnDelete();

            $table->string('other_reason', 255)->nullable();

            $table->string('status', 20)
                ->default('active');
        });
    }

    public function down(): void
    {
        Schema::table('salon_staff_leaves', function (Blueprint $table) {
            $table->dropForeign(['reason_id']);
            $table->dropColumn([
                'reason_id',
                'other_reason',
                'status',
            ]);
        });
    }
};
