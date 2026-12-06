<?php

namespace Database\Factories;

use App\Enums\ProjectDueReason;
use App\Models\KitchenProject;
use App\Models\Plan;
use App\Models\PlanProject;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PlanProject>
 */
class PlanProjectFactory extends Factory
{
    protected $model = PlanProject::class;

    public function definition(): array
    {
        return [
            'plan_id' => Plan::factory(),
            'kitchen_project_id' => KitchenProject::factory(),
            // The plan's first night, which with the factory's Sunday shop is a Monday.
            'prep_date' => fn (array $attributes) => Plan::query()->findOrFail($attributes['plan_id'])->first_night,
            'reason' => ProjectDueReason::Due,
            'done_on' => null,
        ];
    }

    public function done(string $on): static
    {
        return $this->state(['done_on' => $on]);
    }
}
