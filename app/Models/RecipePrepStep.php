<?php

namespace App\Models;

use Database\Factories\RecipePrepStepFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One piece of upstream prep for a recipe — "soak the beans", 24 hours ahead.
 *
 * Which day a step falls on is not the step's to say: it depends on the night and
 * on dinner time, so it is App\Reminders\AheadOfDinner's rule (MM-14), and
 * DueAhead::isAheadOfTheDay() answers "is it the day before". The old
 * lead >= 24 hours shortcut that stood here was removed in MM-13.
 *
 * @property string $description
 * @property int $lead_time_hours
 * @property int $position
 *
 * @method static RecipePrepStepFactory factory($count = null, $state = [])
 */
class RecipePrepStep extends Model
{
    /** @use HasFactory<RecipePrepStepFactory> */
    use HasFactory;

    protected $fillable = [
        'recipe_id',
        'description',
        'lead_time_hours',
        'position',
    ];

    protected function casts(): array
    {
        return [
            'lead_time_hours' => 'integer',
            'position' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Recipe, $this>
     */
    public function recipe(): BelongsTo
    {
        return $this->belongsTo(Recipe::class);
    }
}
