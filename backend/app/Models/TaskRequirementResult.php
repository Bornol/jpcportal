<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The AI's evidence-based finding for one requirement inside one assessment.
 */
class TaskRequirementResult extends Model
{
    protected $fillable = [
        'task_progress_assessment_id',
        'task_requirement_id',
        'status',
        'weight',
        'completion_ratio',
        'contribution',
        'evidence_reference',
        'ai_explanation',
        'confidence',
        'validated_at',
    ];

    protected function casts(): array
    {
        return [
            'weight' => 'decimal:2',
            'completion_ratio' => 'decimal:4',
            'contribution' => 'decimal:2',
            'confidence' => 'decimal:4',
            'validated_at' => 'datetime',
        ];
    }

    public function assessment(): BelongsTo
    {
        return $this->belongsTo(TaskProgressAssessment::class, 'task_progress_assessment_id');
    }

    public function requirement(): BelongsTo
    {
        return $this->belongsTo(TaskRequirement::class, 'task_requirement_id');
    }
}
