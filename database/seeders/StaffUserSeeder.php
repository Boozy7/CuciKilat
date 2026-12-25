<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;

class StaffUserSeeder extends Seeder
{
    public function run(): void
    {
        // Gunakan STAFF_ADMIN_EMAIL / STAFF_ADMIN_PASSWORD di App Settings / .env untuk production.
        $email = trim((string) env('STAFF_ADMIN_EMAIL', 'admin@cucikilat.local'));
        $password = (string) env('STAFF_ADMIN_PASSWORD', 'password');

        User::updateOrCreate(
            ['email' => $email !== '' ? $email : 'admin@cucikilat.local'],
            [
                'name' => 'Petugas CuciKilat',
                'password' => $password !== '' ? $password : 'password',
            ],
        );
    }
}
