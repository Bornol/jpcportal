<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Institution-managed calendar event.
 *
 * Tasks, announcements and report deadlines stay in their own tables and are
 * merged by the unified calendar service; this model covers the categories the
 * schema previously had no home for (school events, holidays, meetings,
 * academic/HR/department activities).
 */
class CalendarEvent extends Model
{
    use HasFactory;

    public const CATEGORIES = [
        'school_event' => 'School Event',
        'regular_holiday' => 'Regular Holiday',
        'special_holiday' => 'Special Non-Working Holiday',
        'academic_activity' => 'Academic Activity',
        'meeting' => 'Meeting',
        'hr_activity' => 'HR Activity',
        'department_activity' => 'Department Activity',
        'other' => 'Other Authorized Event',
    ];

    /** Categories only an administrator may create, edit or delete. */
    public const ADMIN_ONLY_CATEGORIES = [
        'school_event',
        'regular_holiday',
        'special_holiday',
        'academic_activity',
        'other',
    ];

    public const STATUSES = ['draft', 'published', 'cancelled'];

    protected $fillable = [
        'title',
        'description',
        'category',
        'start_date',
        'end_date',
        'start_time',
        'end_time',
        'all_day',
        'location',
        'organizer',
        'department_id',
        'audience_type',
        'audience_id',
        'status',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'start_date' => 'date',
            'end_date' => 'date',
            'all_day' => 'boolean',
        ];
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Events that overlap the requested inclusive date window.
     */
    public function scopeOverlapping(Builder $query, string $from, string $to): Builder
    {
        return $query->whereDate('start_date', '<=', $to)
            ->where(function (Builder $q) use ($from) {
                $q->whereDate('end_date', '>=', $from)
                    ->orWhere(function (Builder $inner) use ($from) {
                        $inner->whereNull('end_date')->whereDate('start_date', '>=', $from);
                    });
            });
    }

    /**
     * Audience and department visibility for the signed-in user.
     */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        $role = $user->roleName();
        $departmentId = $user->employee?->department_id;

        // Administrators manage the whole institution and may see drafts.
        if ($role === 'admin') {
            return $query;
        }

        // HR already holds institution-wide employee visibility; they see every
        // published event plus anything they created.
        if ($role === 'hr') {
            return $query->where(function (Builder $q) use ($user) {
                $q->where('status', 'published')->orWhere('created_by', $user->id);
            });
        }

        return $query
            ->where(function (Builder $q) use ($user) {
                $q->where('status', 'published')->orWhere('created_by', $user->id);
            })
            ->where(function (Builder $q) use ($user, $role, $departmentId) {
                $q->where('audience_type', 'all')
                    ->orWhere(fn (Builder $inner) => $inner->where('audience_type', 'role')->where('audience_id', $role))
                    ->orWhere(fn (Builder $inner) => $inner->where('audience_type', 'user')->where('audience_id', (string) $user->id));

                if ($departmentId !== null) {
                    $q->orWhere(fn (Builder $inner) => $inner
                        ->where('audience_type', 'department')
                        ->where('audience_id', (string) $departmentId));
                }
            })
            ->where(function (Builder $q) use ($departmentId) {
                $q->whereNull('department_id');

                if ($departmentId !== null) {
                    $q->orWhere('department_id', $departmentId);
                }
            });
    }
}
