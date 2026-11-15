<?php

namespace Database\Factories;

use App\Models\Workspace;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Workspace>
 */
class WorkspaceFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $name = Str::limit(fake()->company(), 100, '');

        return [
            'name' => $name,
            // The random suffix keeps slugs unique when company names repeat.
            'slug' => Str::slug($name).'-'.Str::lower(Str::random(8)),
            'timezone' => 'UTC',
        ];
    }

    public function onboarded(): static
    {
        return $this->state(fn (array $attributes) => [
            'onboarded_at' => now(),
        ]);
    }
}
