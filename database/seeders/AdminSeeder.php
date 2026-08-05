<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;

class AdminSeeder extends Seeder
{
    public function run(): void
    {
        User::updateOrCreate(
            ['email' => 'peter@aiapply.co'],
            [
                'name' => 'Peter',
                'auth_provider' => 'slack',
                'is_admin' => true,
                'email_verified_at' => now(),
            ],
        );
    }
}
