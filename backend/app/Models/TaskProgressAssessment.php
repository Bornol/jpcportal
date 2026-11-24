<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Immutable snapshot of one AI validation run. The calculated percentage and
 * every requirement finding are stored together so a later reassessment can
 * never rewrite the evidence behind an earlier progress entry.
 */
class TaskProgressAssessment extends Model
{
    public const STATUS_COMPLETED = 'completed';

    public const STATUS_PARTIALLY_COMPLETED = 'partially_completed';

    public const STATUS_NEEDS_REVISION = 'needs_revision';

    public const STATUS_UNABLE_TO_VERIFY = 'unable_to_verify';

    public const STATUS_NOT_STARTED = 'not_started';

    public const STATUS_NO_EVIDENCE = 'no_evidence';

    public const STATUSES = [
        self::STATUS_COMPLETED,
        self::STATUS_PARTIALLY_COMPLETED,
        self::STATUS_NEEDS_REVISION,
        self::STATUS_UNABLE_TO_VERIFY,
        self::STATUS_NOT_STARTED,
        self::STATUS_NO_EVIDENCE,
    ];

    protected $fillable = [
        'task_id',
        'task_assignment_id',
        'task_submission_id',
        'report_id',
        'trigger',
        'status',
        'previous_progress',
        'calculated_progress',
        'confidence',
        'assessment_source',
        'model',
        'ai_explanation',
        'unsupported_claims',
        'recommendations',
        'requirement_snapshot',
        'evidence_summary',
        'reviewer_confirmation',
        'reviewed_by',
        'reviewer_notes',
        'confirmed_at',
    ];

    protected function casts(): array
    {
        return [
            'previous_progress' => 'decimal:2',
            'calculated_progress' => 'decimal:2',
            'confidence' => 'decimal:4',
            'unsupported_claims' => 'array',
            'recommendations' => 'array',
            'requirement_snapshot' => 'array',
            'evidence_summary' => 'array',
            'confirmed_at' => 'datetime',
        ];
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    public function assignment(): BelongsTo
    {
        return $this->belongsTo(TaskAssignment::class, 'task_assignment_id');
    }

    public function submission(): BelongsTo
    {
        return $this->belongsTo(TaskSubmission::class, 'task_submission_id');
    }

    public function report(): BelongsTo
    {
        return $this->belongsTo(Report::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function results(): HasMany
    {
        return $this->hasMany(TaskRequirementResult::class)->orderBy('id');
    }

    public function progressEntries(): HasMany
    {
        return $this->hasMany(TaskProgress::class, 'task_progress_assessment_id');
    }
}
