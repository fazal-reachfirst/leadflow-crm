<?php

namespace Database\Factories;

use App\Enums\LeadSource;
use App\Enums\LeadStatus;
use App\Models\Lead;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Leads are tenant-owned: create them inside an active WorkspaceContext
 * (e.g. WorkspaceContext::runAs), which fills workspace_id.
 *
 * @extends Factory<Lead>
 */
class LeadFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'company' => fake()->optional(0.8)->company(),
            'email' => fake()->safeEmail(),
            'phone' => fake()->phoneNumber(),
            'source' => fake()->randomElement(LeadSource::cases()),
            'status' => LeadStatus::New,
            'service' => fake()->randomElement(['Website design', 'SEO', 'Google Ads', 'Social media', 'Branding']),
            'estimated_value' => fake()->randomFloat(2, 500, 20000),
            'notes' => null,
        ];
    }

    public function status(LeadStatus $status): static
    {
        return $this->state(fn (array $attributes) => ['status' => $status]);
    }
}
