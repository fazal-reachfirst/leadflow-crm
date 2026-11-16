<?php

namespace Database\Factories;

use App\Enums\TaskPriority;
use App\Models\Task;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Tasks are tenant-owned: create them inside an active WorkspaceContext.
 *
 * @extends Factory<Task>
 */
class TaskFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'title' => fake()->randomElement(['Call back', 'Send proposal', 'Follow up by email', 'Book a meeting']),
            'description' => null,
            'due_date' => today()->addDays(fake()->numberBetween(1, 10)),
            'priority' => TaskPriority::Medium,
        ];
    }
}
