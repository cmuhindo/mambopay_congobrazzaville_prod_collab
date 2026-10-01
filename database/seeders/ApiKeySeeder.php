<?php

namespace Database\Seeders;

use App\Models\ApiKey;
use Illuminate\Database\Seeder;

class ApiKeySeeder extends Seeder
{
    public function run()
    {
        ApiKey::create([
            'user' => 'joseph@thinvoid.com',
            'auth_key' => 'x7k9mPqR3tWvL8nZ2cY6bF5hJ4gT1rD',
            'name' => 'Joseph Kayizi',
            'active' => true
        ]);
    }
}