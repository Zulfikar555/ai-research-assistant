<?php

namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\BotMessage>
 */
class BotMessageFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'chat_id' => (string) $this->faker->numberBetween(1000000000, 9999999999),
            'direction' => 'in',
            'command' => null,
            'text' => $this->faker->sentence(),
            'telegram_message_id' => $this->faker->numberBetween(1, 99999),
            'status' => 'received',
            'error' => null,
        ];
    }
}
