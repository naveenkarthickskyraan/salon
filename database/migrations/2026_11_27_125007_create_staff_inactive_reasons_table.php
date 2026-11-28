<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 1. master table
        Schema::create('staff_inactive_reasons', function (Blueprint $table) {
            $table->id();
            $table->string('name', 60);
            $table->boolean('requires_dates')->default(false);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        $now = now();
        DB::table('staff_inactive_reasons')->insert([
            ['id' => 1, 'name' => 'On Leave',                'requires_dates' => true,  'sort_order' => 1, 'created_at' => $now, 'updated_at' => $now],
            ['id' => 2, 'name' => 'Sick Leave',              'requires_dates' => false, 'sort_order' => 2, 'created_at' => $now, 'updated_at' => $now],
            ['id' => 3, 'name' => 'Resigned',                'requires_dates' => false, 'sort_order' => 3, 'created_at' => $now, 'updated_at' => $now],
            ['id' => 4, 'name' => 'Temporarily Unavailable', 'requires_dates' => false, 'sort_order' => 4, 'created_at' => $now, 'updated_at' => $now],
            ['id' => 5, 'name' => 'Performance Issues',      'requires_dates' => false, 'sort_order' => 5, 'created_at' => $now, 'updated_at' => $now],
            ['id' => 6, 'name' => 'Maternity Leave',         'requires_dates' => false, 'sort_order' => 6, 'created_at' => $now, 'updated_at' => $now],
            ['id' => 7, 'name' => 'Other',                   'requires_dates' => false, 'sort_order' => 7, 'created_at' => $now, 'updated_at' => $now],
        ]);

        // 2. staff: drop the old text/date columns, add the reason id
        $old = array_values(array_filter(
            ['inactive_reason', 'leave_start_date', 'leave_end_date'],
            fn ($c) => Schema::hasColumn('salon_staff', $c)
        ));

        Schema::table('salon_staff', function (Blueprint $table) use ($old) {
            if ($old) {
                $table->dropColumn($old);
            }
            $table->foreignId('inactive_reason_id')->nullable()->after('is_active')
                ->constrained('staff_inactive_reasons')->nullOnDelete();
        });

        // 3. leaves table: only start and end date (the reason is always "On Leave")
        if (Schema::hasTable('salon_staff_leaves')) {
            if (Schema::hasColumn('salon_staff_leaves', 'reason')) {
                Schema::table('salon_staff_leaves', fn (Blueprint $table) => $table->dropColumn('reason'));
            }
        } else {
            Schema::create('salon_staff_leaves', function (Blueprint $table) {
                $table->id();
                $table->foreignId('salon_staff_id')->constrained('salon_staff')->cascadeOnDelete();
                $table->date('start_date');
                $table->date('end_date');
                $table->timestamps();

                $table->index(['salon_staff_id', 'start_date', 'end_date']);
            });
        }
    }

    public function down(): void
    {
        Schema::table('salon_staff', function (Blueprint $table) {
            $table->dropConstrainedForeignId('inactive_reason_id');
        });

        Schema::dropIfExists('staff_inactive_reasons');
    }
};