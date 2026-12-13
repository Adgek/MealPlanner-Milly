<?php

namespace Database\Factories;

use App\Enums\ReminderKind;
use App\Models\ReminderPost;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ReminderPost>
 */
class ReminderPostFactory extends Factory
{
    protected $model = ReminderPost::class;

    public function definition(): array
    {
        return [
            'kind' => ReminderKind::Dinner,
            'day' => CarbonImmutable::parse('2026-01-13')->toDateString(),
            'claimed_at' => null,
            'posted_at' => null,
            'slack_ts' => null,
        ];
    }

    /** A reminder Slack has taken. */
    public function posted(): static
    {
        return $this->state(fn () => [
            'claimed_at' => CarbonImmutable::parse('2026-01-13 20:00:00'),
            'posted_at' => CarbonImmutable::parse('2026-01-13 20:00:01'),
            'slack_ts' => '1768334401.000100',
        ]);
    }

    /** A run has taken the reminder, and nothing is known about the outcome yet. */
    public function claimed(): static
    {
        return $this->state(fn () => [
            'claimed_at' => CarbonImmutable::parse('2026-01-13 20:00:00'),
        ]);
    }
}
