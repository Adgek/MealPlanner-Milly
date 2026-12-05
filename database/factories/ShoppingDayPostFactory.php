<?php

namespace Database\Factories;

use App\Models\ShoppingDayPost;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ShoppingDayPost>
 */
class ShoppingDayPostFactory extends Factory
{
    protected $model = ShoppingDayPost::class;

    public function definition(): array
    {
        return [
            'shopping_date' => CarbonImmutable::parse('2026-01-14')->toDateString(),
            'claimed_at' => null,
            'posted_at' => null,
            'slack_ts' => null,
            'list_posted' => false,
            'checked_in_at' => null,
        ];
    }

    /** A shop whose plan Slack has taken. */
    public function posted(): static
    {
        return $this->state(fn () => [
            'claimed_at' => CarbonImmutable::parse('2026-01-13 19:00:00'),
            'posted_at' => CarbonImmutable::parse('2026-01-13 19:00:01'),
            'slack_ts' => '1768344001.000100',
            'list_posted' => true,
        ]);
    }

    /** A posted shop the outside missed-post check has been told about (MM-10). */
    public function checkedIn(): static
    {
        return $this->posted()->state(fn () => [
            'checked_in_at' => CarbonImmutable::parse('2026-01-13 19:00:02'),
        ]);
    }

    /** A run has taken the post, and nothing is known about the outcome yet. */
    public function claimed(): static
    {
        return $this->state(fn () => [
            'claimed_at' => CarbonImmutable::parse('2026-01-13 19:00:00'),
        ]);
    }
}
