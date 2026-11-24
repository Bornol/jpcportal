<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One authored (or deterministically derived) validation requirement for a
 * task. Weights are always normalised to sum to 100 across active rows.
 */
class TaskRequirement extends Model
{
    protected $fillable = [
        'task_id',
        'description',
        'weight',
        'position',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'weight' => 'decimal:2',
            'position' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    public function results(): HasMany
    {
        return $this->hasMany(TaskRequirementResult::class);
    }
}
