<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class AdminUserSeeder extends Seeder
{
    public function run(): void
    {
        // Jangan pernah menimpa password admin yang sudah ada.
        if (User::where('email', 'admin@kosan.com')->exists()) {
            return;
        }

        $password = (string) env('ADMIN_SEED_PASSWORD', '');
        if ($password === '') {
            $password = Str::random(24);
            $this->command?->warn("Password admin acak (catat sekarang): {$password}");
        }

        User::create([
            'email' => 'admin@kosan.com',
            'name' => 'Administrator Kosan',
            'phone' => '081234567890',
            'password' => Hash::make($password),
            'role' => 'admin',
            'must_change_password' => false,
        ]);
    }
}
