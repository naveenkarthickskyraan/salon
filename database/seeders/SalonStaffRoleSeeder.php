<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\SalonStaffRole;

class SalonStaffRoleSeeder extends Seeder
{
    public function run(): void
    {
        $roles = [
            'Senior Stylist',
            'Hair Stylist',
            'Beautician',
            'Makeup Artist',
            'Nail Technician',
            'Skin Therapist',
            'Massage Therapist',
            'Spa Therapist',
            'Others',
        ];

        foreach ($roles as $role) {
            SalonStaffRole::firstOrCreate([
                'name' => $role,
            ]);
        }
    }
}