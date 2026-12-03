<?php

namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\BotChat>
 */
class BotChatFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'chat_id' => (string) $this->faker->unique()->numberBetween(1000000000, 9999999999),
            'chat_type' => 'private',
            'first_name' => $this->faker->firstName(),
            'username' => $this->faker->unique()->userName(),
            'bound_at' => now(),
            'last_seen_at' => now(),
        ];
    }
}
