<?php

namespace App\Models;

use App\Models\Concerns\BelongsToDepartment;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

class Quiz extends Model
{
    use BelongsToDepartment, SoftDeletes;

    protected $fillable = [
        'teacher_id',
        'title',
        'subject',
        'topic',
        'quiz_type',
        'instructions',
        'reference_pdf_name',
        'reference_pdf_text',
        'reference_pdf_data',
        'questions',
        'is_published',
        'allow_review',
        'generated_by_ai',
        'target_type',
        'target_sections',
        'target_student_ids',
        'time_limit_minutes',
        'shuffle_questions',
        'due_at',
        'department',
    ];

    protected function casts(): array
    {
        return [
            'questions' => 'array',
            'is_published' => 'boolean',
            'allow_review' => 'boolean',
            'generated_by_ai' => 'boolean',
            'target_sections' => 'array',
            'target_student_ids' => 'array',
            'time_limit_minutes' => 'integer',
            'shuffle_questions' => 'boolean',
            'due_at' => 'datetime',
            'deleted_at' => 'datetime',
        ];
    }

    public function isPastDue(?Carbon $referenceTime = null): bool
    {
        if ($this->due_at === null) {
            return false;
        }

        return ($referenceTime ?? Carbon::now())->greaterThanOrEqualTo($this->due_at);
    }

    public function teacher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'teacher_id');
    }

    public function attempts(): HasMany
    {
        return $this->hasMany(QuizAttempt::class);
    }
}
