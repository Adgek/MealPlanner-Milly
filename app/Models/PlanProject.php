<?php

namespace App\Models;

use App\Enums\ProjectDueReason;
use Carbon\CarbonImmutable;
use Database\Factories\PlanProjectFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A kitchen project on a plan's prep block (MM-12).
 *
 * Placed by App\Kitchen\KitchenProjects when the plan is made, and marked done
 * there too. Its ingredients are on that plan's grocery list whether or not it is
 * done yet: they were bought for it.
 *
 * @property int $plan_id
 * @property int $kitchen_project_id
 * @property CarbonImmutable $prep_date
 * @property ProjectDueReason $reason
 * @property CarbonImmutable|null $done_on
 *
 * @method static PlanProjectFactory factory($count = null, $state = [])
 */
class PlanProject extends Model
{
    /** @use HasFactory<PlanProjectFactory> */
    use HasFactory;

    protected $fillable = [
        'plan_id',
        'kitchen_project_id',
        'prep_date',
        'reason',
        'done_on',
    ];

    protected function casts(): array
    {
        return [
            // Calendar dates, not instants (AGENTS.md).
            'prep_date' => 'immutable_date',
            'done_on' => 'immutable_date',
            'reason' => ProjectDueReason::class,
        ];
    }

    public function isDone(): bool
    {
        return $this->done_on !== null;
    }

    /**
     * @return BelongsTo<Plan, $this>
     */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    /**
     * @return BelongsTo<KitchenProject, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(KitchenProject::class, 'kitchen_project_id');
    }
}
