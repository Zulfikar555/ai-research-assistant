<?php

namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\MendeleyConnection>
 */
class MendeleyConnectionFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'status' => 'connected',
            'profile_name' => $this->faker->name(),
            'profile_email' => $this->faker->safeEmail(),
            'mendeley_user_id' => $this->faker->uuid(),
            'source' => 'vault',
            'access_token' => null,
            'refresh_token' => null,
            'token_expires_at' => null,
            'auto_sync' => true,
            'library_count' => 0,
            'connected_at' => now(),
            'last_sync_at' => null,
            'last_error' => null,
        ];
    }
}
