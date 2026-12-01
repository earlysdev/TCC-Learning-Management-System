<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Quiz;
use App\Models\QuizAttempt;
use App\Models\SecurityLog;
use App\Models\User;
use App\Services\LmsAiService;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class QuizController extends Controller
{
    public function __construct(private readonly LmsAiService $ai) {}

    public function teacherDashboard(Request $request): JsonResponse
    {
        $user = $request->user();
        $isAuthorized = in_array($user?->role, ['teacher', 'principal', 'dean', 'developer'], true);
        abort_unless($isAuthorized, 403, 'Your account does not have access to this area.');

        $query = Quiz::query();
        if ($user->role === 'teacher') {
            $query->where('teacher_id', $user->id);
        } else {
            $query->visibleTo($user);
        }
        $quizzes = $query->with('teacher:id,name,grade,section,role')
            ->withCount('attempts')
            ->withAvg('attempts', 'percentage')
            ->latest()
            ->get();
        $quizzes->each(fn (Quiz $quiz) => $this->repairQuizQuestionsIfNeeded($quiz));

        $deletedQuizzes = collect();
        if ($this->hasDueAndTrashColumns()) {
            $trashedQuery = Quiz::onlyTrashed();
            if ($user->role === 'teacher') {
                $trashedQuery->where('teacher_id', $user->id);
            } else {
                $trashedQuery->visibleTo($user);
            }
            $deletedQuizzes = $trashedQuery
                ->with('teacher:id,name,grade,section,role')
                ->withCount('attempts')
                ->withAvg('attempts', 'percentage')
                ->latest('deleted_at')
                ->get();
        }

        return response()->json([
            'handled_year_level' => $user->role === 'teacher' ? $user->yearLevelLabel() : null,
            'metrics' => [
                'quizzes' => $quizzes->count(),
                'published' => $quizzes->where('is_published', true)->count(),
                'submissions' => $quizzes->sum('attempts_count'),
                'average' => round((float) ($quizzes->avg('attempts_avg_percentage') ?? 0), 1),
                'deleted' => $deletedQuizzes->count(),
            ],
            'quizzes' => $quizzes->map(fn (Quiz $quiz) => $this->teacherQuizPayload($quiz)),
            'deleted_quizzes' => $deletedQuizzes->map(fn (Quiz $quiz) => $this->teacherQuizPayload($quiz))->values(),
        ]);
    }

    public function trashedQuizzes(Request $request): JsonResponse
    {
        $user = $request->user();
        $isAuthorized = in_array($user?->role, ['teacher', 'principal', 'dean', 'developer'], true);
        abort_unless($isAuthorized, 403, 'Your account does not have access to this area.');

        if (! $this->hasDueAndTrashColumns()) {
            return response()->json(['quizzes' => []]);
        }

        $query = Quiz::onlyTrashed();
        if ($user->role === 'teacher') {
            $query->where('teacher_id', $user->id);
        } else {
            $query->visibleTo($user);
        }

        $trashed = $query
            ->with('teacher:id,name,grade,section,role')
            ->withCount('attempts')
            ->withAvg('attempts', 'percentage')
            ->latest('deleted_at')
            ->get();

        return response()->json([
            'quizzes' => $trashed->map(fn (Quiz $quiz) => $this->teacherQuizPayload($quiz))->values(),
        ]);
    }

    public function teacherInsights(Request $request): JsonResponse
    {
        $user = $request->user();
        $isAuthorized = in_array($user?->role, ['teacher', 'principal', 'dean', 'developer'], true);
        abort_unless($isAuthorized, 403, 'Your account does not have access to this area.');

        $validated = $request->validate([
            'quiz_id' => ['nullable', 'integer'],
            'refresh' => ['nullable', 'boolean'],
        ]);

        $query = Quiz::query();
        if ($user->role === 'teacher') {
            $query->where('teacher_id', $user->id);
        } else {
            $query->visibleTo($user);
        }

        $allQuizzes = $query
            ->with('teacher:id,name,grade,section,role')
            ->withCount('attempts')
            ->latest()
            ->get();

        $selectedQuizId = isset($validated['quiz_id']) ? (int) $validated['quiz_id'] : null;
        if ($selectedQuizId !== null) {
            $selectedQuiz = $allQuizzes->firstWhere('id', $selectedQuizId);
            abort_unless($selectedQuiz !== null, 404, 'Quiz not found or outside your teaching scope.');
            $scopedQuizzes = new \Illuminate\Database\Eloquent\Collection([$selectedQuiz]);
        } else {
            $scopedQuizzes = $allQuizzes;
        }

        $scopedQuizzes->loadMissing('attempts.student:id,name,lrn,grade,section,email');

        $handledYearLevel = $user->role === 'teacher' ? $user->yearLevelLabel() : null;
        $telemetry = $this->buildTeacherTelemetry($scopedQuizzes, $handledYearLevel);
        $aiInsights = $this->ai->teacherInsights($telemetry, (bool) ($validated['refresh'] ?? false));

        return response()->json([
            'selected_quiz_id' => $selectedQuizId,
            'quizzes' => $allQuizzes->map(fn (Quiz $q): array => [
                'id' => $q->id,
                'title' => $q->title,
                'subject' => $q->subject,
                'topic' => $q->topic,
                'is_published' => (bool) $q->is_published,
                'attempts_count' => (int) ($q->attempts_count ?? 0),
            ])->values()->all(),
            ...$telemetry,
            'ai' => $aiInsights,
        ]);
    }


    public function store(Request $request): JsonResponse
    {
        $this->requireRole($request, 'teacher');
        $input = $request->validate([
            'title' => ['nullable', 'string', 'max:200'],
            'subject' => ['required', 'string', 'max:100'],
            'topic' => ['required', 'string', 'max:120'],
            'quiz_type' => ['sometimes', 'in:formative,summative'],
            'allow_review' => ['sometimes', 'boolean'],
            'count' => ['nullable', 'integer', 'between:1,50'],
            'type_counts' => ['sometimes', 'nullable', 'array'],
            'type_counts.*' => ['integer', 'between:0,50'],
            'instructions' => ['nullable', 'string'],
            'time_limit_minutes' => ['nullable', 'integer', 'between:1,300'],
            'due_at' => ['required', 'date'],
            'target_type' => ['sometimes', 'in:all,section,individual'],
            'target_sections' => ['sometimes', 'nullable', 'array'],
            'questions' => ['sometimes', 'array', 'min:1'],
            'generate_with_ai' => ['sometimes', 'boolean'],
            'difficulty' => ['sometimes', 'in:easy,medium,challenging'],
            'pdf_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'pdf_text' => ['sometimes', 'nullable', 'string', 'max:500000'],
            'pdf_base64' => ['sometimes', 'nullable', 'string', 'max:12000000'],
        ], [
            'due_at.required' => 'Due Date & Time is required.',
            'due_at.date' => 'Please enter a valid Due Date & Time.',
        ]);

        $cleanTopic = trim($input['topic']);
        $typeCounts = is_array($input['type_counts'] ?? null) ? $input['type_counts'] : [];
        $typePlan = $this->ai->normalizeTypeCounts($typeCounts, (int) ($input['count'] ?? 5));
        $questionCount = max(1, min(50, array_sum($typePlan)));
        $pdf = $this->extractPdfInput($request, $input);
        $hasPdf = ! empty($pdf['name']) || ! empty($pdf['text']) || ! empty($pdf['base64']);
        $useAi = (bool) ($input['generate_with_ai'] ?? $hasPdf);
        $difficulty = (string) ($input['difficulty'] ?? 'medium');

        $generatedByAi = false;
        if (! empty($input['questions'])) {
            $questions = $this->normalizeQuizQuestions($input['questions']);
        } elseif ($useAi) {
            $generated = $this->ai->generateQuiz(
                trim($input['subject']),
                $cleanTopic,
                $questionCount,
                $difficulty,
                $pdf['text'],
                $pdf['base64'],
                $pdf['name'],
                $typeCounts,
            );
            $questions = $generated['questions'];
            $generatedByAi = true;
        } else {
            $questions = array_map(fn (int $i) => [
                'type' => 'multiple_choice',
                'prompt' => '',
                'skill' => $cleanTopic,
                'points' => 1,
                'options' => ['', '', '', ''],
                'correct_index' => 0,
            ], range(1, $questionCount));
        }

        $defaultInstructions = 'Answer all questions within the time limit. Exiting full-screen, switching tabs, or opening unauthorized tools is monitored.';
        $dueAt = $this->parseRequiredFutureDueAt($input['due_at'] ?? null);

        $quiz = DB::transaction(function () use ($request, $input, $cleanTopic, $questions, $generatedByAi, $pdf, $defaultInstructions, $dueAt): Quiz {
            $title = $this->resolveSequentialQuizTitle(
                (int) $request->user()->id,
                trim($input['subject']),
                $input['title'] ?? null,
                false
            );

            $createAttributes = [
                'teacher_id' => $request->user()->id,
                'department' => $this->resolveTargetDepartment($request),
                'title' => $title,
                'subject' => trim($input['subject']),
                'topic' => $cleanTopic,
                'instructions' => ! empty(trim((string) ($input['instructions'] ?? ''))) ? trim((string) $input['instructions']) : $defaultInstructions,
                'questions' => $questions,
                'allow_review' => (bool) ($input['allow_review'] ?? true),
                'generated_by_ai' => $generatedByAi,
                'target_type' => $input['target_type'] ?? 'all',
                'target_sections' => $input['target_sections'] ?? null,
                'time_limit_minutes' => $input['time_limit_minutes'] ?? 15,
            ];

            if ($this->hasDueAndTrashColumns() && $dueAt !== null) {
                $createAttributes['due_at'] = $dueAt;
            }

            if ($this->ensurePdfColumns()) {
                $createAttributes['quiz_type'] = $input['quiz_type'] ?? 'formative';
                $createAttributes['reference_pdf_name'] = $pdf['name'];
                $createAttributes['reference_pdf_text'] = $pdf['text'];
                if (! empty($pdf['base64']) && strlen($pdf['base64']) <= 12_000_000) {
                    $createAttributes['reference_pdf_data'] = $pdf['base64'];
                }
            }

            return Quiz::create($createAttributes);
        });

        ActivityLog::record(
            $request->user(),
            'create_quiz',
            'Quiz Created',
            'Created ' . ($generatedByAi ? 'generated' : 'manual') . " quiz \"{$quiz->title}\" ({$quiz->subject})"
                . (! empty($pdf['name']) ? " with PDF \"{$pdf['name']}\"" : '')
                . ($dueAt ? ' due ' . $dueAt->format('M j, Y g:i A') : ''),
            $request
        );

        return response()->json(['quiz' => $this->teacherQuizPayload($quiz)], 201);
    }

    public function generate(Request $request): JsonResponse
    {
        $this->requireRole($request, 'teacher');
        $isPreviewOnly = $request->boolean('preview_only');
        $input = $request->validate([
            'quiz_id' => ['sometimes', 'nullable', 'integer'],
            'title' => ['nullable', 'string', 'max:200'],
            'subject' => ['required', 'string', 'max:100'],
            'topic' => ['required', 'string', 'max:120'],
            'quiz_type' => ['sometimes', 'in:formative,summative'],
            'allow_review' => ['sometimes', 'boolean'],
            'time_limit_minutes' => ['sometimes', 'nullable', 'integer', 'between:1,300'],
            'due_at' => [Rule::requiredIf(! $isPreviewOnly), 'nullable', 'date'],
            'count' => ['sometimes', 'nullable', 'integer', 'between:1,50'],
            'type_counts' => ['sometimes', 'nullable', 'array'],
            'type_counts.*' => ['integer', 'between:0,50'],
            'difficulty' => ['sometimes', 'in:easy,medium,challenging'],
            'instructions' => ['sometimes', 'nullable', 'string'],
            'target_type' => ['sometimes', 'in:all,section,individual'],
            'target_sections' => ['sometimes', 'nullable', 'array'],
            'pdf_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'pdf_text' => ['sometimes', 'nullable', 'string', 'max:500000'],
            'pdf_base64' => ['sometimes', 'nullable', 'string', 'max:12000000'],
            'preview_only' => ['sometimes', 'boolean'],
        ], [
            'due_at.required' => 'Due Date & Time is required.',
            'due_at.date' => 'Please enter a valid Due Date & Time.',
        ]);
        $cleanTopic = trim($input['topic']);
        $difficulty = (string) ($input['difficulty'] ?? 'medium');
        $typeCounts = is_array($input['type_counts'] ?? null) ? $input['type_counts'] : [];
        $typePlan = $this->ai->normalizeTypeCounts($typeCounts, (int) ($input['count'] ?? 5));
        $targetCount = max(1, min(50, array_sum($typePlan)));
        $pdf = $this->extractPdfInput($request, $input);

        // Hydrate stored PDF binary bytes (and text if omitted) when generating from an existing quiz unless PDF was explicitly cleared
        $pdfCleared = array_key_exists('pdf_name', $input) && empty($pdf['name']);
        if (! empty($input['quiz_id']) && empty($pdf['base64']) && ! $pdfCleared) {
            $existingQuiz = Quiz::find((int) $input['quiz_id']);
            if ($existingQuiz && $existingQuiz->teacher_id === $request->user()->id) {
                $pdf['name'] = $pdf['name'] ?: $existingQuiz->reference_pdf_name;
                $pdf['text'] = $pdf['text'] ?: $existingQuiz->reference_pdf_text;
                $pdf['base64'] = $existingQuiz->reference_pdf_data;
                if (empty($pdf['text']) && ! empty($pdf['base64'])) {
                    $decoded = @base64_decode(preg_replace('/\s+/', '', (string) $pdf['base64']) ?? '', true);
                    if (is_string($decoded) && $decoded !== '') {
                        $pdf['text'] = $this->ai->extractTextFromPdfBinary($decoded) ?: null;
                    }
                }
            }
        }

        $generated = $this->ai->generateQuiz(
            trim($input['subject']),
            $cleanTopic,
            $targetCount,
            $difficulty,
            $pdf['text'],
            $pdf['base64'],
            $pdf['name'],
            $typeCounts,
        );

        // If preview_only is passed (e.g. from inside the Generate Quiz modal or Editor), return generated questions directly
        if (! empty($input['preview_only'])) {
            ActivityLog::record(
                $request->user(),
                'generate_quiz',
                'Quiz Questions Generated',
                "Generated {$targetCount} questions (" . implode(', ', array_map(fn ($k, $v) => "{$v} {$k}", array_keys($typePlan), $typePlan)) . ") for \"{$cleanTopic}\""
                    . (! empty($pdf['name']) ? " from PDF \"{$pdf['name']}\"" : ''),
                $request
            );

            return response()->json([
                'questions' => $generated['questions'],
                'generation_source' => $generated['source'],
                'reference_pdf_name' => $pdf['name'],
                'reference_pdf_text' => $pdf['text'],
            ]);
        }

        $defaultInstructions = 'Answer all questions within the time limit. Exiting full-screen, switching tabs, or opening unauthorized tools is monitored.';
        $dueAt = $this->parseRequiredFutureDueAt($input['due_at'] ?? null);

        $quiz = DB::transaction(function () use ($request, $input, $cleanTopic, $generated, $pdf, $defaultInstructions, $dueAt): Quiz {
            $cleanTitle = $this->resolveSequentialQuizTitle(
                (int) $request->user()->id,
                trim($input['subject']),
                $input['title'] ?? null,
                false
            );

            $createAttributes = [
                'teacher_id' => $request->user()->id,
                'department' => $this->resolveTargetDepartment($request),
                'title' => $cleanTitle,
                'subject' => trim($input['subject']),
                'topic' => $cleanTopic,
                'instructions' => ! empty(trim((string) ($input['instructions'] ?? ''))) ? trim((string) $input['instructions']) : $defaultInstructions,
                'questions' => $generated['questions'],
                'allow_review' => (bool) ($input['allow_review'] ?? true),
                'generated_by_ai' => true,
                'target_type' => $input['target_type'] ?? 'all',
                'target_sections' => $input['target_sections'] ?? null,
                'time_limit_minutes' => $input['time_limit_minutes'] ?? 15,
            ];

            if ($this->hasDueAndTrashColumns() && $dueAt !== null) {
                $createAttributes['due_at'] = $dueAt;
            }

            if ($this->ensurePdfColumns()) {
                $createAttributes['quiz_type'] = $input['quiz_type'] ?? 'formative';
                $createAttributes['reference_pdf_name'] = $pdf['name'];
                $createAttributes['reference_pdf_text'] = $pdf['text'];
                if (! empty($pdf['base64']) && strlen($pdf['base64']) <= 12_000_000) {
                    $createAttributes['reference_pdf_data'] = $pdf['base64'];
                }
            }

            return Quiz::create($createAttributes);
        });

        ActivityLog::record(
            $request->user(),
            'generate_quiz',
            'AI Quiz Generated',
            "Generated quiz \"{$quiz->title}\" ({$quiz->subject}) with {$targetCount} questions"
                . (! empty($pdf['name']) ? " from PDF \"{$pdf['name']}\"" : ''),
            $request
        );

        return response()->json(['quiz' => $this->teacherQuizPayload($quiz), 'generation_source' => $generated['source']], 201);
    }

    public function duplicate(Request $request, Quiz $quiz): JsonResponse
    {
        $this->requireRole($request, 'teacher');
        abort_unless($quiz->teacher_id === $request->user()->id, 403, 'Unauthorized to duplicate this quiz.');

        $this->ensurePdfColumns();

        $duplicatedQuiz = DB::transaction(function () use ($request, $quiz): Quiz {
            $newTitle = $this->resolveSequentialQuizTitle(
                (int) $request->user()->id,
                (string) $quiz->subject,
                (string) $quiz->title,
                true
            );

            // Deep-copy questions array so original and duplicate never share mutable references
            $rawQuestions = is_array($quiz->questions)
                ? json_decode(json_encode($quiz->questions), true)
                : [];
            $copiedQuestions = is_array($rawQuestions) && count($rawQuestions) > 0
                ? $this->normalizeQuizQuestions($rawQuestions)
                : [];

            $attributes = [
                'teacher_id' => $request->user()->id,
                'department' => $quiz->department ?: $request->user()->departmentCode(),
                'title' => $newTitle,
                'subject' => $quiz->subject,
                'topic' => $quiz->topic,
                'instructions' => $quiz->instructions,
                'questions' => $copiedQuestions,
                'is_published' => false,
                'allow_review' => (bool) $quiz->allow_review,
                'generated_by_ai' => (bool) $quiz->generated_by_ai,
                'target_type' => $quiz->target_type ?? 'all',
                'target_sections' => is_array($quiz->target_sections) ? array_values($quiz->target_sections) : null,
                'target_student_ids' => is_array($quiz->target_student_ids) ? array_values($quiz->target_student_ids) : null,
                'time_limit_minutes' => $quiz->time_limit_minutes ?? 15,
                'shuffle_questions' => (bool) ($quiz->shuffle_questions ?? false),
            ];

            if ($this->hasDueAndTrashColumns() && $quiz->due_at !== null && $quiz->due_at->gt(Carbon::now())) {
                $attributes['due_at'] = $quiz->due_at;
            }

            if ($this->ensurePdfColumns()) {
                $attributes['quiz_type'] = ($quiz->quiz_type ?? 'formative') === 'summative' ? 'summative' : 'formative';
                $attributes['reference_pdf_name'] = $quiz->reference_pdf_name;
                $attributes['reference_pdf_text'] = $quiz->reference_pdf_text;
                $attributes['reference_pdf_data'] = $quiz->reference_pdf_data;
            }

            return Quiz::create($attributes);
        });

        ActivityLog::record(
            $request->user(),
            'duplicate_quiz',
            'Quiz Duplicated',
            "Duplicated quiz \"{$quiz->title}\" as \"{$duplicatedQuiz->title}\" ({$duplicatedQuiz->subject})",
            $request
        );

        return response()->json([
            'message' => "Quiz duplicated as \"{$duplicatedQuiz->title}\".",
            'quiz' => $this->teacherQuizPayload($duplicatedQuiz->fresh()->loadCount('attempts')),
        ], 201);
    }

    public function destroy(Request $request, Quiz $quiz): JsonResponse
    {
        $this->requireRole($request, 'teacher');
        abort_unless($quiz->teacher_id === $request->user()->id, 403, 'Unauthorized to delete this quiz.');

        $deletedTitle = $quiz->title;
        $deletedSubject = $quiz->subject;

        DB::transaction(function () use ($quiz): void {
            if ($quiz->is_published) {
                $quiz->is_published = false;
                $quiz->save();
            }
            $quiz->delete();
        });

        ActivityLog::record(
            $request->user(),
            'delete_quiz',
            'Quiz Moved to Deleted Quizzes',
            "Moved quiz \"{$deletedTitle}\" ({$deletedSubject}) to Deleted Quizzes",
            $request
        );

        return response()->json([
            'message' => "Quiz \"{$deletedTitle}\" moved to Deleted Quizzes.",
        ]);
    }

    public function restore(Request $request, int $quizId): JsonResponse
    {
        $this->requireRole($request, 'teacher');

        if (! $this->hasDueAndTrashColumns()) {
            abort(404, 'Deleted quiz recovery is unavailable on the current database schema.');
        }

        $quiz = Quiz::onlyTrashed()->where('id', $quizId)->firstOrFail();
        abort_unless((int) $quiz->teacher_id === (int) $request->user()->id, 403, 'Unauthorized to restore this quiz.');

        DB::transaction(function () use ($quiz): void {
            $courseKey = $this->normalizeCourseKey((string) $quiz->subject);
            $titleLower = mb_strtolower(trim((string) $quiz->title), 'UTF-8');

            $hasTitleConflict = Quiz::query()
                ->where('teacher_id', $quiz->teacher_id)
                ->get(['id', 'title', 'subject'])
                ->contains(fn (Quiz $activeQuiz): bool => $this->normalizeCourseKey((string) $activeQuiz->subject) === $courseKey
                    && mb_strtolower(trim((string) $activeQuiz->title), 'UTF-8') === $titleLower);

            if ($hasTitleConflict) {
                $quiz->title = $this->resolveSequentialQuizTitle(
                    (int) $quiz->teacher_id,
                    (string) $quiz->subject,
                    (string) $quiz->title,
                    true
                );
            }

            $quiz->is_published = false;
            $quiz->save();
            $quiz->restore();
        });

        $restoredQuiz = $quiz->fresh()->load('teacher:id,name,grade,section,role')->loadCount('attempts')->loadAvg('attempts', 'percentage');

        ActivityLog::record(
            $request->user(),
            'restore_quiz',
            'Quiz Restored',
            "Retrieved quiz \"{$restoredQuiz->title}\" ({$restoredQuiz->subject}) from Deleted Quizzes",
            $request
        );

        return response()->json([
            'message' => "Quiz \"{$restoredQuiz->title}\" restored.",
            'quiz' => $this->teacherQuizPayload($restoredQuiz),
        ]);
    }

    public function forceDestroy(Request $request, int $quizId): JsonResponse
    {
        $this->requireRole($request, 'teacher');

        if (! $this->hasDueAndTrashColumns()) {
            abort(404, 'Deleted quiz management is unavailable on the current database schema.');
        }

        $quiz = Quiz::onlyTrashed()->where('id', $quizId)->firstOrFail();
        abort_unless((int) $quiz->teacher_id === (int) $request->user()->id, 403, 'Unauthorized to permanently delete this quiz.');

        $deletedTitle = $quiz->title;
        $deletedSubject = $quiz->subject;

        DB::transaction(function () use ($quiz): void {
            QuizAttempt::where('quiz_id', $quiz->id)->delete();
            if (Schema::hasTable('quiz_live_sessions')) {
                DB::table('quiz_live_sessions')->where('quiz_id', $quiz->id)->delete();
            }
            $quiz->forceDelete();
        });

        ActivityLog::record(
            $request->user(),
            'force_delete_quiz',
            'Quiz Permanently Deleted',
            "Permanently removed quiz \"{$deletedTitle}\" ({$deletedSubject})",
            $request
        );

        return response()->json([
            'message' => "Quiz \"{$deletedTitle}\" permanently deleted.",
        ]);
    }

    public function update(Request $request, Quiz $quiz): JsonResponse
    {
        $this->requireRole($request, 'teacher');
        abort_unless($quiz->teacher_id === $request->user()->id, 403, 'Unauthorized to edit this quiz.');

        $input = $request->validate([
            'title' => ['sometimes', 'nullable', 'string', 'max:200'],
            'subject' => ['sometimes', 'string', 'max:100'],
            'topic' => ['sometimes', 'string', 'max:120'],
            'quiz_type' => ['sometimes', 'in:formative,summative'],
            'instructions' => ['sometimes', 'string'],
            'allow_review' => ['sometimes', 'boolean'],
            'time_limit_minutes' => ['sometimes', 'nullable', 'integer', 'between:1,300'],
            'due_at' => [Rule::requiredIf(fn () => $this->hasDueAndTrashColumns() && $quiz->due_at === null), 'filled', 'date'],
            'shuffle_questions' => ['sometimes', 'boolean'],
            'target_type' => ['sometimes', 'in:all,section,individual'],
            'target_sections' => ['sometimes', 'nullable', 'array'],
            'target_student_ids' => ['sometimes', 'nullable', 'array'],
            'reference_pdf_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'reference_pdf_text' => ['sometimes', 'nullable', 'string', 'max:500000'],
            'pdf_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'pdf_text' => ['sometimes', 'nullable', 'string', 'max:500000'],
            'pdf_base64' => ['sometimes', 'nullable', 'string', 'max:12000000'],
            'questions' => ['sometimes', 'array', 'min:1'],
            'questions.*.type' => ['sometimes', 'nullable', 'string', 'in:multiple_choice,identification,true_false,multiple_answer,essay'],
            'questions.*.prompt' => ['required_with:questions', 'string'],
            'questions.*.options' => ['sometimes', 'nullable', 'array', 'max:8'],
            'questions.*.correct_index' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'questions.*.correct_indices' => ['sometimes', 'nullable', 'array'],
            'questions.*.correct_indices.*' => ['integer', 'min:0'],
            'questions.*.correct_answer' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'questions.*.points' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100'],
            'questions.*.skill' => ['sometimes', 'nullable', 'string', 'max:120'],
        ], [
            'due_at.required' => 'Due Date & Time is required.',
            'due_at.filled' => 'Due Date & Time cannot be cleared.',
            'due_at.date' => 'Please enter a valid Due Date & Time.',
        ]);

        if (isset($input['questions']) && is_array($input['questions'])) {
            $input['questions'] = $this->normalizeQuizQuestions($input['questions']);
        }

        $pdf = $this->extractPdfInput($request, $input);
        unset($input['pdf_name'], $input['pdf_text'], $input['pdf_base64']);

        if ($this->ensurePdfColumns()) {
            $explicitlyRemovedPdf = array_key_exists('reference_pdf_name', $input)
                && $input['reference_pdf_name'] === null
                && $pdf['name'] === null;

            if ($explicitlyRemovedPdf) {
                $input['reference_pdf_name'] = null;
                $input['reference_pdf_text'] = null;
                $input['reference_pdf_data'] = null;
            } else {
                if ($pdf['name'] !== null || array_key_exists('reference_pdf_name', $input)) {
                    $input['reference_pdf_name'] = $pdf['name'] ?? $input['reference_pdf_name'] ?? null;
                }
                if ($pdf['text'] !== null || array_key_exists('reference_pdf_text', $input)) {
                    $input['reference_pdf_text'] = $pdf['text'] ?? $input['reference_pdf_text'] ?? null;
                }
                if (!empty($pdf['base64']) && strlen($pdf['base64']) <= 12_000_000) {
                    $input['reference_pdf_data'] = $pdf['base64'];
                }
            }
        } else {
            unset($input['reference_pdf_name'], $input['reference_pdf_text'], $input['quiz_type']);
        }

        $this->applyNormalizedDueAt(
            $input,
            $quiz,
            requireFuture: true,
            allowUnchangedExisting: (bool) $quiz->is_published
        );

        if (! $quiz->is_published) {
            $this->assertEffectiveFutureDueAt($quiz, $input);
        }

        DB::transaction(function () use ($request, $quiz, &$input): void {
            if (array_key_exists('title', $input)) {
                $input['title'] = $this->resolveSequentialQuizTitle(
                    (int) $request->user()->id,
                    (string) ($input['subject'] ?? $quiz->subject),
                    $input['title'] ?? null,
                    false,
                    (int) $quiz->id
                );
            }

            $quiz->update($input);
        });

        $freshQuiz = $quiz->fresh()->loadCount('attempts');

        ActivityLog::record(
            $request->user(),
            'update_quiz',
            'Quiz Updated',
            "Updated quiz \"{$freshQuiz->title}\" ({$freshQuiz->subject})"
                . ($freshQuiz->due_at ? ' due ' . $freshQuiz->due_at->format('M j, Y g:i A') : ''),
            $request
        );

        return response()->json([
            'message' => 'Quiz updated successfully.',
            'quiz' => $this->teacherQuizPayload($freshQuiz),
        ]);
    }

    public function publish(Request $request, Quiz $quiz): JsonResponse
    {
        $this->requireRole($request, 'teacher');
        abort_unless($quiz->teacher_id === $request->user()->id, 403, 'Unauthorized.');
        
        $publishingNow = $request->boolean('is_published');
        $input = $request->validate([
            'is_published' => ['required', 'boolean'],
            'quiz_type' => ['sometimes', 'in:formative,summative'],
            'allow_review' => ['sometimes', 'boolean'],
            'target_type' => ['sometimes', 'in:all,section,individual'],
            'target_sections' => ['sometimes', 'nullable', 'array'],
            'target_student_ids' => ['sometimes', 'nullable', 'array'],
            'time_limit_minutes' => ['sometimes', 'nullable', 'integer', 'between:1,300'],
            'due_at' => [
                Rule::requiredIf(fn () => $this->hasDueAndTrashColumns() && $publishingNow && $quiz->due_at === null),
                $publishingNow ? 'filled' : 'nullable',
                'date',
            ],
            'shuffle_questions' => ['sometimes', 'boolean'],
        ], [
            'due_at.required' => 'Due Date & Time is required before publishing.',
            'due_at.filled' => 'Due Date & Time cannot be cleared on a published quiz.',
            'due_at.date' => 'Please enter a valid Due Date & Time.',
        ]);

        if (! $this->ensurePdfColumns()) {
            unset($input['quiz_type']);
        }

        $this->applyNormalizedDueAt(
            $input,
            $quiz,
            requireFuture: $publishingNow,
            allowUnchangedExisting: false
        );

        if ($publishingNow) {
            $this->assertEffectiveFutureDueAt($quiz, $input);
        }
        
        $wasPublished = (bool) $quiz->is_published;
        $quiz->update($input);

        if (!$wasPublished && $quiz->is_published) {
            ActivityLog::record(
                $request->user(),
                'publish_quiz',
                'Quiz Published',
                "Published quiz \"{$quiz->title}\" ({$quiz->subject})"
                    . ($quiz->due_at ? ' (Due ' . $quiz->due_at->format('M j, Y g:i A') . ')' : ''),
                $request
            );

            $quiz->loadMissing('teacher:id,grade,section,role');
            $quizDept = $quiz->department ?: config('lms.default_department', 'CIT');
            $dueSuffix = $quiz->due_at
                ? ' Closes ' . $quiz->due_at->copy()->timezone(config('app.timezone', 'Asia/Manila'))->format('M j, Y g:i A') . '.'
                : '';
            $students = User::where('role', 'student')
                ->where('department', $quizDept)
                ->get();
            foreach ($students as $student) {
                if ($this->isStudentEligible($student, $quiz)) {
                    $sameTitleAndTopic = strtolower(trim((string) $quiz->title)) === strtolower(trim((string) $quiz->topic));
                    \App\Models\LmsNotification::create([
                        'user_id' => $student->id,
                        'recipient_role' => 'student',
                        'type' => 'quiz_published',
                        'title' => "New Quiz: {$quiz->title}",
                        'message' => ($sameTitleAndTopic
                            ? "{$quiz->subject} is now open for taking."
                            : "{$quiz->subject} ({$quiz->topic}) is now open for taking.") . $dueSuffix,
                        'data' => ['quiz_id' => $quiz->id],
                        'is_read' => false,
                    ]);
                }
            }
        } elseif ($wasPublished && ! $quiz->is_published) {
            ActivityLog::record(
                $request->user(),
                'unpublish_quiz',
                'Quiz Moved to Draft',
                "Unpublished quiz \"{$quiz->title}\" ({$quiz->subject})",
                $request
            );
        }

        return response()->json(['quiz' => $this->teacherQuizPayload($quiz->fresh()->loadCount('attempts'))]);
    }

    public function submissions(Request $request, Quiz $quiz): JsonResponse
    {
        $user = $request->user();
        $isTeacher = $user->role === 'teacher' && $quiz->teacher_id === $user->id;
        $isAdmin = in_array($user->role, ['principal', 'dean', 'secretary', 'developer'], true);
        abort_unless($isTeacher || $isAdmin, 403, 'Unauthorized to view submissions.');
        if (! $isTeacher) {
            $this->ensureSameDepartment($request, $quiz->department);
        }

        $this->ensurePdfColumns();

        $attempts = QuizAttempt::where('quiz_id', $quiz->id)
            ->with(['student' => fn ($query) => $query->select('id', 'name', 'lrn', 'grade', 'section', 'email')])
            ->latest()
            ->get();

        $quizType = ($quiz->quiz_type ?? 'formative') === 'summative' ? 'summative' : 'formative';
        $liveSessions = $quizType === 'formative' ? $this->buildLiveSessionsList($quiz) : [];

        return response()->json([
            'quiz' => [
                'id' => $quiz->id,
                'title' => $quiz->title,
                'subject' => $quiz->subject,
                'topic' => $quiz->topic,
                'quiz_type' => $quizType,
                'allow_review' => (bool) $quiz->allow_review,
                'question_count' => count($quiz->questions ?? []),
                'target_type' => $quiz->target_type,
                'time_limit_minutes' => $quiz->time_limit_minutes,
                'due_at' => $quiz->due_at?->toIso8601String(),
                'is_closed' => $quiz->isPastDue(),
                'questions' => $quiz->questions ?? [],
            ],
            'live_sessions' => $liveSessions,
            'submissions' => $attempts->map(fn (QuizAttempt $attempt) => [
                'id' => $attempt->id,
                'student' => $attempt->student,
                'score' => $attempt->score,
                'max_score' => $attempt->max_score,
                'percentage' => $attempt->percentage,
                'cheating_attempts_count' => $attempt->cheating_attempts_count ?? 0,
                'violations' => $attempt->violations ?? [],
                'ip_address' => $attempt->ip_address,
                'started_at' => $attempt->started_at,
                'completed_at' => $attempt->completed_at ?? $attempt->created_at,
            ]),
        ]);
    }

    public function liveMonitor(Request $request, Quiz $quiz): JsonResponse
    {
        return $this->submissions($request, $quiz);
    }

    public function studentQuizzes(Request $request): JsonResponse
    {
        $this->requireRole($request, 'student');
        $student = $request->user();
        
        $quizzes = Quiz::query()
            ->where('is_published', true)
            ->visibleTo($student)
            ->with([
                'teacher:id,grade,section,role',
                'attempts' => fn ($query) => $query->where('student_id', $student->id),
            ])
            ->latest()
            ->get();

        // Filter eligible quizzes based on target_type
        $eligibleQuizzes = $quizzes->filter(fn (Quiz $quiz) => $this->isStudentEligible($student, $quiz));

        $startedQuizIds = [];
        try {
            if (Schema::hasTable('quiz_live_sessions')) {
                $startedQuizIds = DB::table('quiz_live_sessions')
                    ->where('student_id', $student->id)
                    ->pluck('quiz_id')
                    ->map(fn ($id) => (int) $id)
                    ->all();
            }
        } catch (\Throwable) {
            $startedQuizIds = [];
        }

        return response()->json(['quizzes' => $eligibleQuizzes->values()->map(function (Quiz $quiz) use ($startedQuizIds): array {
            $this->repairQuizQuestionsIfNeeded($quiz);
            $attempt = $quiz->attempts->first();
            $this->refreshAttemptRecommendationIfNeeded($quiz, $attempt);
            $cleanPdfText = !empty($quiz->reference_pdf_text)
                ? implode(' ', $this->ai->extractCleanSentences((string) $quiz->reference_pdf_text))
                : null;
            $hasStarted = (bool) $attempt || in_array((int) $quiz->id, $startedQuizIds, true);
            return [
                'id' => $quiz->id,
                'title' => $quiz->title,
                'subject' => $quiz->subject,
                'topic' => $quiz->topic,
                'instructions' => $quiz->instructions,
                'reference_pdf_name' => $quiz->reference_pdf_name ?? null,
                'reference_pdf_text' => $cleanPdfText ?: null,
                'has_pdf_data' => !empty($quiz->reference_pdf_data),
                'question_count' => count($quiz->questions ?? []),
                'time_limit_minutes' => $quiz->time_limit_minutes ?? 15,
                'shuffle_questions' => (bool) ($quiz->shuffle_questions ?? false),
                'quiz_type' => ($quiz->quiz_type ?? 'formative') === 'summative' ? 'summative' : 'formative',
                'allow_review' => (bool) $quiz->allow_review,
                'target_type' => $quiz->target_type,
                'due_at' => $quiz->due_at?->toIso8601String(),
                'is_closed' => $quiz->isPastDue(),
                'attempted' => (bool) $attempt,
                'started' => $hasStarted,
                'is_locked' => $hasStarted,
                'score' => $attempt?->score,
                'max_score' => $attempt?->max_score,
                'percentage' => $attempt?->percentage,
                'cheating_attempts_count' => $attempt?->cheating_attempts_count ?? 0,
                'recommendation' => $attempt?->recommendation,
            ];
        })]);
    }

    public function showForStudent(Request $request, Quiz $quiz): JsonResponse
    {
        $this->requireRole($request, 'student');
        abort_unless($quiz->is_published, 404, 'Quiz not found or not published.');
        
        $student = $request->user();
        abort_unless($this->isStudentEligible($student, $quiz), 403, 'This quiz is not assigned to your section or account.');

        $attempt = QuizAttempt::where('quiz_id', $quiz->id)->where('student_id', $student->id)->first();
        if (! $attempt && $quiz->isPastDue()) {
            return response()->json([
                'message' => $this->closedQuizMessage($quiz),
                'is_closed' => true,
                'due_at' => $quiz->due_at?->toIso8601String(),
            ], 403);
        }

        $this->repairQuizQuestionsIfNeeded($quiz);

        $this->refreshAttemptRecommendationIfNeeded($quiz, $attempt);
        $cleanPdfText = !empty($quiz->reference_pdf_text)
            ? implode(' ', $this->ai->extractCleanSentences((string) $quiz->reference_pdf_text))
            : null;

        if (! $attempt) {
            try {
                if (Schema::hasTable('quiz_live_sessions')) {
                    $questions = $quiz->questions ?? [];
                    $maxScore = 0;
                    foreach ($questions as $q) {
                        $maxScore += isset($q['points']) && is_numeric($q['points']) ? max(1, (int) $q['points']) : 1;
                    }
                    $existing = DB::table('quiz_live_sessions')
                        ->where('quiz_id', $quiz->id)
                        ->where('student_id', $student->id)
                        ->first();
                    if (! $existing) {
                        DB::table('quiz_live_sessions')->insert([
                            'quiz_id' => $quiz->id,
                            'student_id' => $student->id,
                            'status' => 'in_progress',
                            'current_question' => 1,
                            'answered_count' => 0,
                            'total_questions' => count($questions),
                            'current_score' => 0,
                            'max_score' => max(1, $maxScore),
                            'answers' => json_encode([]),
                            'cheating_attempts_count' => 0,
                            'time_remaining_seconds' => ($quiz->time_limit_minutes ?? 15) * 60,
                            'started_at' => Carbon::now(),
                            'last_active_at' => Carbon::now(),
                            'created_at' => Carbon::now(),
                            'updated_at' => Carbon::now(),
                        ]);
                    } else {
                        DB::table('quiz_live_sessions')
                            ->where('id', $existing->id)
                            ->update([
                                'status' => 'in_progress',
                                'total_questions' => count($questions),
                                'last_active_at' => Carbon::now(),
                                'updated_at' => Carbon::now(),
                            ]);
                    }
                }
            } catch (\Throwable) {
                // Non-blocking
            }
        }

        return response()->json([
            'quiz' => [
                'id' => $quiz->id,
                'title' => $quiz->title,
                'subject' => $quiz->subject,
                'topic' => $quiz->topic,
                'instructions' => $quiz->instructions,
                'reference_pdf_name' => $quiz->reference_pdf_name ?? null,
                'reference_pdf_text' => $cleanPdfText ?: null,
                'has_pdf_data' => !empty($quiz->reference_pdf_data),
                'time_limit_minutes' => $quiz->time_limit_minutes ?? 15,
                'shuffle_questions' => (bool) ($quiz->shuffle_questions ?? false),
                'quiz_type' => ($quiz->quiz_type ?? 'formative') === 'summative' ? 'summative' : 'formative',
                'allow_review' => (bool) $quiz->allow_review,
                'due_at' => $quiz->due_at?->toIso8601String(),
                'is_closed' => $quiz->isPastDue(),
                'questions' => collect($quiz->questions ?? [])->map(function (array $question): array {
                    $qType = (string) ($question['type'] ?? 'multiple_choice');
                    $hideOptions = in_array($qType, ['identification', 'essay'], true);
                    return [
                        'type' => $qType,
                        'prompt' => $question['prompt'] ?? '',
                        'options' => $hideOptions
                            ? []
                            : ($qType === 'true_false' ? ['True', 'False'] : ($question['options'] ?? [])),
                        'points' => (int) ($question['points'] ?? 1),
                    ];
                })->values(),
            ],
            'attempt' => $attempt ? [
                'score' => $attempt->score,
                'max_score' => $attempt->max_score,
                'percentage' => $attempt->percentage,
                'cheating_attempts_count' => $attempt->cheating_attempts_count ?? 0,
                'violations' => $attempt->violations ?? [],
                'recommendation' => $attempt->recommendation,
                'allow_review' => (bool) $quiz->allow_review,
                'answers' => $attempt->answers ?? [],
                'review_questions' => $quiz->allow_review
                    ? $this->buildReviewQuestions($quiz->questions ?? [], $attempt->answers ?? [])
                    : [],
            ] : null,
        ]);
    }

    public function updateLiveProgress(Request $request, Quiz $quiz): JsonResponse
    {
        $this->requireRole($request, 'student');
        $student = $request->user();
        $this->ensureStudentQuizAccess($student, $quiz);
        $this->ensurePdfColumns();

        $input = $request->validate([
            'answers' => ['nullable', 'array'],
            'question_order' => ['nullable', 'array'],
            'current_question' => ['nullable', 'integer', 'min:1'],
            'time_remaining_seconds' => ['nullable', 'integer', 'min:0'],
            'cheating_attempts_count' => ['nullable', 'integer', 'min:0'],
            'cursor_x' => ['nullable', 'numeric'],
            'cursor_y' => ['nullable', 'numeric'],
            'cursor_trail' => ['nullable', 'array'],
            'hovered_element' => ['nullable', 'string', 'max:255'],
            'scroll_y_pct' => ['nullable', 'numeric'],
            'device_label' => ['nullable', 'string', 'max:180'],
            'viewport_width' => ['nullable', 'integer', 'min:100', 'max:10000'],
            'viewport_height' => ['nullable', 'integer', 'min:100', 'max:10000'],
            'is_fullscreen' => ['nullable', 'boolean'],
            'is_blocked' => ['nullable', 'boolean'],
            'interruption_title' => ['nullable', 'string', 'max:255'],
        ]);

        try {
            if (Schema::hasTable('quiz_live_sessions')) {
                $questions = $quiz->questions ?? [];
                $rawAnswers = is_array($input['answers'] ?? null) ? $input['answers'] : [];
                $answeredCount = 0;
                $currentScore = 0;
                $maxScore = 0;
                $normalizedLiveAnswers = [];

                foreach ($questions as $idx => $question) {
                    $pts = isset($question['points']) && is_numeric($question['points']) ? max(1, (int) $question['points']) : 1;
                    $maxScore += $pts;
                    $ans = $rawAnswers[$idx] ?? $rawAnswers[(string) $idx] ?? null;
                    $eval = $this->evaluateQuestionAnswer($question, $ans);
                    $normalizedLiveAnswers[] = $eval['normalized_answer'];
                    if ($eval['is_answered']) {
                        $answeredCount++;
                        if ($eval['is_correct']) {
                            $currentScore += $pts;
                        }
                    }
                }

                $existing = DB::table('quiz_live_sessions')
                    ->where('quiz_id', $quiz->id)
                    ->where('student_id', $student->id)
                    ->first();

                $telemetryEnvelope = [
                    'answers' => $normalizedLiveAnswers,
                    'question_order' => is_array($input['question_order'] ?? null)
                        ? array_values(array_map('intval', $input['question_order']))
                        : [],
                    'cursor_x' => isset($input['cursor_x']) ? round(max(0, min(100, (float) $input['cursor_x'])), 2) : 50.0,
                    'cursor_y' => isset($input['cursor_y']) ? round(max(0, min(100, (float) $input['cursor_y'])), 2) : 50.0,
                    'cursor_trail' => is_array($input['cursor_trail'] ?? null)
                        ? array_slice($input['cursor_trail'], -12)
                        : [],
                    'hovered_element' => isset($input['hovered_element']) ? (string) $input['hovered_element'] : null,
                    'scroll_y_pct' => isset($input['scroll_y_pct']) ? round(max(0, min(100, (float) $input['scroll_y_pct'])), 2) : 0.0,
                    'device_label' => isset($input['device_label']) ? (string) $input['device_label'] : null,
                    'viewport_width' => isset($input['viewport_width']) ? (int) $input['viewport_width'] : 1366,
                    'viewport_height' => isset($input['viewport_height']) ? (int) $input['viewport_height'] : 768,
                    'is_fullscreen' => array_key_exists('is_fullscreen', $input) ? (bool) $input['is_fullscreen'] : true,
                    'is_blocked' => array_key_exists('is_blocked', $input) ? (bool) $input['is_blocked'] : false,
                    'interruption_title' => isset($input['interruption_title']) ? (string) $input['interruption_title'] : null,
                    'ip_address' => $request->ip(),
                ];

                $payload = [
                    'status' => 'in_progress',
                    'current_question' => (int) ($input['current_question'] ?? max(1, $answeredCount)),
                    'answered_count' => $answeredCount,
                    'total_questions' => count($questions),
                    'current_score' => $currentScore,
                    'max_score' => max(1, $maxScore),
                    'answers' => json_encode($telemetryEnvelope),
                    'cheating_attempts_count' => (int) ($input['cheating_attempts_count'] ?? 0),
                    'time_remaining_seconds' => isset($input['time_remaining_seconds']) ? (int) $input['time_remaining_seconds'] : null,
                    'last_active_at' => Carbon::now(),
                    'updated_at' => Carbon::now(),
                ];

                if ($existing) {
                    if ($existing->status !== 'submitted') {
                        DB::table('quiz_live_sessions')->where('id', $existing->id)->update($payload);
                    }
                } else {
                    $payload['quiz_id'] = $quiz->id;
                    $payload['student_id'] = $student->id;
                    $payload['started_at'] = Carbon::now();
                    $payload['created_at'] = Carbon::now();
                    DB::table('quiz_live_sessions')->insert($payload);
                }
            }
        } catch (\Throwable) {
            // Non-blocking
        }

        return response()->json(['status' => 'ok']);
    }

    public function showPdf(Request $request, Quiz $quiz): JsonResponse
    {
        $user = $request->user();
        abort_unless($user !== null, 401, 'Unauthenticated.');

        if ($user->role === 'student') {
            $this->ensureStudentQuizAccess($user, $quiz);
        } else {
            abort_unless(
                in_array($user->role, ['teacher', 'dean', 'principal', 'secretary', 'developer'], true),
                403,
                'Your account does not have access to this quiz reference.'
            );
            $this->ensureSameDepartment($request, $quiz->department);
        }

        $this->repairQuizQuestionsIfNeeded($quiz);

        $cleanPdfText = !empty($quiz->reference_pdf_text)
            ? implode("\n\n", $this->ai->extractCleanSentences((string) $quiz->reference_pdf_text))
            : null;

        return response()->json([
            'id' => $quiz->id,
            'title' => $quiz->title,
            'subject' => $quiz->subject,
            'topic' => $quiz->topic,
            'instructions' => $quiz->instructions,
            'time_limit_minutes' => $quiz->time_limit_minutes ?? 15,
            'question_count' => count($quiz->questions ?? []),
            'reference_pdf_name' => $quiz->reference_pdf_name ?? null,
            'reference_pdf_text' => $cleanPdfText ?: null,
            'reference_pdf_data' => $quiz->reference_pdf_data ?? null,
            'has_pdf_data' => !empty($quiz->reference_pdf_data),
        ]);
    }

    public function logViolation(Request $request, Quiz $quiz): JsonResponse
    {
        $this->requireRole($request, 'student');
        $student = $request->user();
        $this->ensureStudentQuizAccess($student, $quiz);

        $input = $request->validate([
            'violation_type' => ['required', 'string', 'max:50'],
            'details' => ['nullable', 'string', 'max:255'],
        ]);

        $studentDept = $student->departmentCode();

        SecurityLog::create([
            'user_id' => $student->id,
            'department' => $studentDept,
            'event_type' => 'exam_proctor_violation',
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
            'details' => [
                'quiz_id' => $quiz->id,
                'quiz_title' => $quiz->title,
                'department' => $studentDept,
                'violation_type' => $input['violation_type'],
                'details' => $input['details'] ?? '',
                'timestamp' => Carbon::now()->toIso8601String(),
            ],
        ]);

        return response()->json(['status' => 'logged']);
    }

    public function submit(Request $request, Quiz $quiz): JsonResponse
    {
        $this->requireRole($request, 'student');
        abort_unless($quiz->is_published, 404, 'Quiz not found or not published.');
        
        $student = $request->user();
        abort_unless($this->isStudentEligible($student, $quiz), 403, 'This quiz is not assigned to your section or account.');

        $this->repairQuizQuestionsIfNeeded($quiz);

        $questions = $quiz->questions ?? [];
        $validated = $request->validate([
            'answers' => ['required', 'array', 'size:'.count($questions)],
            'cheating_attempts_count' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'violations' => ['sometimes', 'nullable', 'array'],
            'started_at' => ['sometimes', 'nullable', 'string'],
        ]);

        if (! array_is_list($validated['answers'])) {
            return response()->json(['message' => 'Answers must be submitted in question order.'], 422);
        }

        if (QuizAttempt::where('quiz_id', $quiz->id)->where('student_id', $student->id)->exists()) {
            return response()->json(['message' => 'This quiz has already been submitted.'], 409);
        }

        if ($quiz->isPastDue()) {
            $allowGraceSubmission = false;
            $dueAt = $quiz->due_at;
            if ($dueAt && Carbon::now()->lte($dueAt->copy()->addSeconds(60)) && Schema::hasTable('quiz_live_sessions')) {
                $liveSession = DB::table('quiz_live_sessions')
                    ->where('quiz_id', $quiz->id)
                    ->where('student_id', $student->id)
                    ->where('status', 'in_progress')
                    ->first(['started_at']);
                if ($liveSession && ! empty($liveSession->started_at)) {
                    $allowGraceSubmission = Carbon::parse($liveSession->started_at)->lt($dueAt);
                }
            }

            if (! $allowGraceSubmission) {
                return response()->json([
                    'message' => $this->closedQuizMessage($quiz),
                    'is_closed' => true,
                    'due_at' => $quiz->due_at?->toIso8601String(),
                ], 403);
            }
        }

        $rawSubmittedAnswers = array_values($validated['answers']);
        $answers = [];
        $score = 0;
        $maxScore = 0;
        $answeredCount = 0;
        foreach ($questions as $index => $question) {
            $pts = isset($question['points']) && is_numeric($question['points']) ? max(1, (int) $question['points']) : 1;
            $maxScore += $pts;
            $eval = $this->evaluateQuestionAnswer($question, $rawSubmittedAnswers[$index] ?? null);
            $answers[$index] = $eval['normalized_answer'];
            if ($eval['is_answered']) {
                $answeredCount++;
                if ($eval['is_correct']) {
                    $score += $pts;
                }
            }
        }
        $maxScore = max(1, $maxScore);
        $percentage = round(($score / $maxScore) * 100, 2);

        $recommendation = $this->ai->recommend(
            $quiz->topic,
            $score,
            $maxScore,
            $questions,
            $answers,
            $quiz->reference_pdf_text ?? null,
            $quiz->reference_pdf_name ?? null,
            $quiz->reference_pdf_data ?? null,
        );
        $cheatingCount = (int) ($validated['cheating_attempts_count'] ?? 0);
        $violations = $validated['violations'] ?? [];

        try {
            $attempt = DB::transaction(fn () => QuizAttempt::create([
                'quiz_id' => $quiz->id,
                'student_id' => $student->id,
                'answers' => $answers,
                'score' => $score,
                'max_score' => $maxScore,
                'percentage' => $percentage,
                'cheating_attempts_count' => $cheatingCount,
                'violations' => $violations,
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
                'started_at' => !empty($validated['started_at']) ? Carbon::parse($validated['started_at']) : Carbon::now()->subMinutes(10),
                'completed_at' => Carbon::now(),
                'recommendation' => $recommendation,
            ]));
        } catch (QueryException $error) {
            if (QuizAttempt::where('quiz_id', $quiz->id)->where('student_id', $student->id)->exists()) {
                return response()->json(['message' => 'This quiz has already been submitted.'], 409);
            }
            throw $error;
        }

        try {
            if (Schema::hasTable('quiz_live_sessions')) {
                DB::table('quiz_live_sessions')->updateOrInsert(
                    ['quiz_id' => $quiz->id, 'student_id' => $student->id],
                    [
                        'status' => 'submitted',
                        'answered_count' => $answeredCount,
                        'total_questions' => count($questions),
                        'current_score' => $score,
                        'max_score' => $maxScore,
                        'answers' => json_encode($answers),
                        'cheating_attempts_count' => $cheatingCount,
                        'time_remaining_seconds' => 0,
                        'completed_at' => Carbon::now(),
                        'last_active_at' => Carbon::now(),
                        'updated_at' => Carbon::now(),
                    ]
                );
            }
        } catch (\Throwable) {
            // Non-blocking
        }

        // If cheating was detected, also generate a high-priority SecurityLog
        if ($cheatingCount > 0) {
            $studentDept = $student->departmentCode();
            SecurityLog::create([
                'user_id' => $student->id,
                'department' => $studentDept,
                'event_type' => 'quiz_integrity_violation',
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
                'details' => [
                    'quiz_id' => $quiz->id,
                    'quiz_title' => $quiz->title,
                    'department' => $studentDept,
                    'cheating_attempts_count' => $cheatingCount,
                    'violations_sample' => array_slice($violations, 0, 5),
                    'score' => $score,
                    'max_score' => $maxScore,
                ],
            ]);
        }

        ActivityLog::record(
            $student,
            'submit_quiz',
            'Quiz Submitted',
            "Submitted quiz \"{$quiz->title}\" ({$quiz->subject}) with score {$score}/{$maxScore} ({$percentage}%)",
            $request
        );

        return response()->json([
            'attempt' => [
                'score' => $attempt->score,
                'max_score' => $attempt->max_score,
                'percentage' => $attempt->percentage,
                'cheating_attempts_count' => $attempt->cheating_attempts_count,
                'recommendation' => $attempt->recommendation,
                'allow_review' => (bool) $quiz->allow_review,
                'answers' => $answers,
                'review_questions' => $quiz->allow_review
                    ? $this->buildReviewQuestions($questions, $answers)
                    : [],
            ]
        ], 201);
    }

    /**
     * Refresh legacy attempt recommendations so:
     * 1) Perfect scores have zero improvement steps or external links, and
     * 2) Non-perfect scores on PDF quizzes provide Learning Ideas derived directly from the attached PDF.
     */
    private function refreshAttemptRecommendationIfNeeded(Quiz $quiz, ?QuizAttempt $attempt): void
    {
        if (! $attempt) {
            return;
        }

        $score = (int) $attempt->score;
        $maxScore = max(1, (int) $attempt->max_score);
        $rec = is_array($attempt->recommendation) ? $attempt->recommendation : [];
        $source = (string) ($rec['source'] ?? '');
        $hasPdf = ! empty($quiz->reference_pdf_name) || ! empty($quiz->reference_pdf_text) || ! empty($quiz->reference_pdf_data);

        // Case 1: Perfect score should have no improvement steps or links
        if ($score >= $maxScore) {
            if (! empty($rec['action_steps']) || ! empty($rec['references']) || ! empty($rec['focus_topics']) || ! in_array($source, ['perfect', 'pdf-perfect'], true)) {
                $updated = [
                    'summary' => 'Perfect Score! You answered every question correctly and demonstrated 100% mastery of this assessment. No further study improvements or reference links are needed.',
                    'focus_topics' => [],
                    'action_steps' => [],
                    'references' => [],
                    'source' => $hasPdf ? 'pdf-perfect' : 'perfect',
                ];
                $attempt->recommendation = $updated;
                try {
                    $attempt->save();
                } catch (\Throwable) {
                    // Non-blocking
                }
            }
            return;
        }

        // Case 2: Non-perfect score with an attached PDF whose recommendation was generated before pdf-learning-ideas
        if ($hasPdf && ! in_array($source, ['pdf-learning-ideas', 'gemini-pdf'], true)) {
            $updated = $this->ai->recommend(
                (string) $quiz->topic,
                $score,
                $maxScore,
                $quiz->questions ?? [],
                is_array($attempt->answers) ? $attempt->answers : [],
                $quiz->reference_pdf_text ?? null,
                $quiz->reference_pdf_name ?? null,
                null, // Fast local PDF learning ideas refresh on read
            );
            $attempt->recommendation = $updated;
            try {
                $attempt->save();
            } catch (\Throwable) {
                // Non-blocking
            }
        }
    }

    /**
     * Build detailed question review payload when allow_review is enabled.
     *
     * @param array<int, array<string, mixed>> $questions
     * @param array<int, mixed> $answers
     * @return array<int, array<string, mixed>>
     */
    private function buildReviewQuestions(array $questions, array $answers): array
    {
        $review = [];
        foreach (array_values($questions) as $idx => $question) {
            $qType = (string) ($question['type'] ?? 'multiple_choice');
            $eval = $this->evaluateQuestionAnswer($question, $answers[$idx] ?? null);
            $correctIdx = (int) ($question['correct_index'] ?? 0);
            $options = $qType === 'true_false'
                ? ['True', 'False']
                : array_values(is_array($question['options'] ?? null) ? $question['options'] : []);
            $correctIndices = is_array($question['correct_indices'] ?? null) && !empty($question['correct_indices'])
                ? array_values(array_map('intval', $question['correct_indices']))
                : [$correctIdx];
            $correctAnswer = (string) ($question['correct_answer'] ?? ($options[$correctIdx] ?? ''));

            $review[] = [
                'type' => $qType,
                'prompt' => (string) ($question['prompt'] ?? ''),
                'options' => $options,
                'points' => isset($question['points']) && is_numeric($question['points']) ? max(1, (int) $question['points']) : 1,
                'skill' => (string) ($question['skill'] ?? 'Core Concepts'),
                'correct_index' => $correctIdx,
                'correct_indices' => $correctIndices,
                'correct_answer' => $correctAnswer,
                'student_answer' => $eval['normalized_answer'],
                'is_correct' => $eval['is_correct'],
            ];
        }
        return $review;
    }

    /**
     * Normalize question array from Quiz Editor Modal across all 5 question types.
     *
     * @param array<int, array<string, mixed>> $questions
     * @return array<int, array<string, mixed>>
     */
    private function normalizeQuizQuestions(array $questions): array
    {
        $validTypes = ['multiple_choice', 'identification', 'true_false', 'multiple_answer', 'essay'];
        $normalized = [];

        foreach (array_values($questions) as $q) {
            $type = in_array($q['type'] ?? '', $validTypes, true) ? (string) $q['type'] : 'multiple_choice';
            $prompt = trim((string) ($q['prompt'] ?? ''));
            $skill = trim((string) ($q['skill'] ?? 'General Knowledge')) ?: 'General Knowledge';
            $points = isset($q['points']) && is_numeric($q['points']) ? max(1, min(100, (int) $q['points'])) : 1;

            if ($type === 'true_false') {
                $cIdx = ((int) ($q['correct_index'] ?? 0)) === 1 ? 1 : 0;
                $normalized[] = [
                    'type' => 'true_false',
                    'prompt' => $prompt,
                    'skill' => $skill,
                    'points' => $points,
                    'options' => ['True', 'False'],
                    'correct_index' => $cIdx,
                    'correct_indices' => [$cIdx],
                    'correct_answer' => $cIdx === 1 ? 'False' : 'True',
                ];
                continue;
            }

            if ($type === 'identification') {
                $ans = trim((string) ($q['correct_answer'] ?? ($q['options'][0] ?? '')));
                $normalized[] = [
                    'type' => 'identification',
                    'prompt' => $prompt,
                    'skill' => $skill,
                    'points' => $points,
                    'options' => [$ans, $ans],
                    'correct_index' => 0,
                    'correct_indices' => [0],
                    'correct_answer' => $ans,
                ];
                continue;
            }

            if ($type === 'essay') {
                $rubric = trim((string) ($q['correct_answer'] ?? ($q['options'][0] ?? '')));
                $normalized[] = [
                    'type' => 'essay',
                    'prompt' => $prompt,
                    'skill' => $skill,
                    'points' => $points,
                    'options' => [$rubric ?: 'Essay', 'Essay'],
                    'correct_index' => 0,
                    'correct_indices' => [0],
                    'correct_answer' => $rubric,
                ];
                continue;
            }

            $rawOpts = is_array($q['options'] ?? null) ? array_values(array_map(fn ($o) => trim((string) $o), $q['options'])) : [];
            while (count($rawOpts) < 2) {
                $rawOpts[] = 'Option '.chr(65 + count($rawOpts));
            }
            $options = array_slice($rawOpts, 0, 6);
            $correctIdx = isset($q['correct_index']) && is_numeric($q['correct_index'])
                ? max(0, min(count($options) - 1, (int) $q['correct_index']))
                : 0;
            $rawIndices = is_array($q['correct_indices'] ?? null) && !empty($q['correct_indices'])
                ? array_values(array_unique(array_filter(
                    array_map('intval', $q['correct_indices']),
                    fn (int $i) => $i >= 0 && $i < count($options)
                )))
                : [$correctIdx];
            sort($rawIndices);
            if ($rawIndices === []) {
                $rawIndices = [$correctIdx];
            }

            $normalized[] = [
                'type' => $type,
                'prompt' => $prompt,
                'skill' => $skill,
                'points' => $points,
                'options' => $options,
                'correct_index' => $type === 'multiple_answer' ? $rawIndices[0] : $correctIdx,
                'correct_indices' => $type === 'multiple_answer' ? $rawIndices : [$correctIdx],
                'correct_answer' => $options[$correctIdx] ?? '',
            ];
        }

        return $normalized;
    }

    /**
     * Evaluate a student's answer for any question type (multiple_choice, identification, true_false, multiple_answer, essay).
     *
     * @param array<string, mixed> $question
     * @return array{is_answered: bool, is_correct: bool, normalized_answer: mixed}
     */
    private function evaluateQuestionAnswer(array $question, mixed $rawAnswer): array
    {
        $type = (string) ($question['type'] ?? 'multiple_choice');

        if ($type === 'identification') {
            $studentText = is_string($rawAnswer)
                ? trim($rawAnswer)
                : (is_numeric($rawAnswer) && (int) $rawAnswer !== -1 ? trim((string) $rawAnswer) : '');
            $isAnswered = $studentText !== '';
            $expectedRaw = (string) ($question['correct_answer'] ?? ($question['options'][0] ?? ''));
            $variants = array_filter(array_map(
                fn (string $s) => strtolower(preg_replace('/\s+/', ' ', trim($s, " \t\n\r\0\x0B.,;:?!\"'")) ?? ''),
                preg_split('/[,|\/]/', $expectedRaw) ?: [$expectedRaw]
            ));
            $normalizedStudent = strtolower(preg_replace('/\s+/', ' ', trim($studentText, " \t\n\r\0\x0B.,;:?!\"'")) ?? '');
            $isCorrect = $isAnswered && $normalizedStudent !== '' && in_array($normalizedStudent, $variants, true);

            return [
                'is_answered' => $isAnswered,
                'is_correct' => $isCorrect,
                'normalized_answer' => $studentText,
            ];
        }

        if ($type === 'essay') {
            $studentText = is_string($rawAnswer)
                ? trim($rawAnswer)
                : '';
            $isAnswered = $studentText !== '';
            $wordCount = count(array_filter(preg_split('/\s+/', $studentText) ?: []));
            $isCorrect = $isAnswered && ($wordCount >= 3 || strlen($studentText) >= 12);

            return [
                'is_answered' => $isAnswered,
                'is_correct' => $isCorrect,
                'normalized_answer' => $studentText,
            ];
        }

        if ($type === 'multiple_answer') {
            $selected = [];
            if (is_array($rawAnswer)) {
                foreach ($rawAnswer as $val) {
                    if (is_numeric($val) && (int) $val >= 0) {
                        $selected[] = (int) $val;
                    }
                }
            } elseif (is_numeric($rawAnswer) && (int) $rawAnswer >= 0) {
                $selected[] = (int) $rawAnswer;
            }
            $selected = array_values(array_unique($selected));
            sort($selected);

            $expected = is_array($question['correct_indices'] ?? null) && !empty($question['correct_indices'])
                ? array_values(array_unique(array_map('intval', $question['correct_indices'])))
                : [(int) ($question['correct_index'] ?? 0)];
            sort($expected);

            $isAnswered = count($selected) > 0;
            $isCorrect = $isAnswered && $selected === $expected;

            return [
                'is_answered' => $isAnswered,
                'is_correct' => $isCorrect,
                'normalized_answer' => $selected,
            ];
        }

        // Default: multiple_choice & true_false
        $choiceIdx = ($rawAnswer !== null && is_numeric($rawAnswer)) ? (int) $rawAnswer : -1;
        $isAnswered = $choiceIdx >= 0;
        $correctIdx = (int) ($question['correct_index'] ?? 0);

        return [
            'is_answered' => $isAnswered,
            'is_correct' => $isAnswered && $choiceIdx === $correctIdx,
            'normalized_answer' => $choiceIdx,
        ];
    }

    /**
     * Build active live sessions list for Formative quizzes.
     *
     * @return array<int, array<string, mixed>>
     */
    private function buildLiveSessionsList(Quiz $quiz): array
    {
        try {
            $this->ensurePdfColumns();
            if (! Schema::hasTable('quiz_live_sessions')) {
                return [];
            }

            $submittedIds = QuizAttempt::where('quiz_id', $quiz->id)->pluck('student_id')->map(fn ($id) => (int) $id)->all();

            $rows = DB::table('quiz_live_sessions')
                ->join('users', 'quiz_live_sessions.student_id', '=', 'users.id')
                ->where('quiz_live_sessions.quiz_id', $quiz->id)
                ->where('quiz_live_sessions.status', 'in_progress')
                ->orderByDesc('quiz_live_sessions.last_active_at')
                ->select([
                    'quiz_live_sessions.*',
                    'users.name as student_name',
                    'users.email as student_email',
                    'users.section as student_section',
                    'users.grade as student_grade',
                ])
                ->get();

            $result = [];
            foreach ($rows as $row) {
                if (in_array((int) $row->student_id, $submittedIds, true)) {
                    continue;
                }
                $totalQ = max(1, (int) ($row->total_questions ?: count($quiz->questions ?? [])));
                $answered = max(0, (int) $row->answered_count);
                $progressPct = round(($answered / $totalQ) * 100);

                $decoded = is_string($row->answers) ? json_decode($row->answers, true) : (is_array($row->answers) ? $row->answers : []);
                $liveAnswers = [];
                $questionOrder = [];
                $cursorX = 50.0;
                $cursorY = 50.0;
                $cursorTrail = [];
                $hoveredElement = null;
                $scrollYPct = 0.0;
                $deviceLabel = 'Desktop Browser';
                $viewportWidth = 1366;
                $viewportHeight = 768;
                $isFullscreen = true;
                $isBlocked = false;
                $interruptionTitle = null;
                $ipAddress = null;

                if (is_array($decoded)) {
                    if (array_key_exists('answers', $decoded) && is_array($decoded['answers'])) {
                        $liveAnswers = array_values($decoded['answers']);
                        $questionOrder = is_array($decoded['question_order'] ?? null) ? array_values(array_map('intval', $decoded['question_order'])) : [];
                        $cursorX = isset($decoded['cursor_x']) ? (float) $decoded['cursor_x'] : 50.0;
                        $cursorY = isset($decoded['cursor_y']) ? (float) $decoded['cursor_y'] : 50.0;
                        $cursorTrail = is_array($decoded['cursor_trail'] ?? null) ? $decoded['cursor_trail'] : [];
                        $hoveredElement = isset($decoded['hovered_element']) ? (string) $decoded['hovered_element'] : null;
                        $scrollYPct = isset($decoded['scroll_y_pct']) ? (float) $decoded['scroll_y_pct'] : 0.0;
                        $deviceLabel = !empty($decoded['device_label']) ? (string) $decoded['device_label'] : 'Desktop Browser';
                        $viewportWidth = isset($decoded['viewport_width']) ? (int) $decoded['viewport_width'] : 1366;
                        $viewportHeight = isset($decoded['viewport_height']) ? (int) $decoded['viewport_height'] : 768;
                        $isFullscreen = array_key_exists('is_fullscreen', $decoded) ? (bool) $decoded['is_fullscreen'] : true;
                        $isBlocked = array_key_exists('is_blocked', $decoded) ? (bool) $decoded['is_blocked'] : false;
                        $interruptionTitle = isset($decoded['interruption_title']) ? (string) $decoded['interruption_title'] : null;
                        $ipAddress = isset($decoded['ip_address']) ? (string) $decoded['ip_address'] : null;
                    } elseif (array_is_list($decoded)) {
                        $liveAnswers = array_values($decoded);
                    }
                }

                $result[] = [
                    'id' => (int) $row->id,
                    'student_id' => (int) $row->student_id,
                    'student_name' => $row->student_name ?? 'Unknown Student',
                    'student_email' => $row->student_email ?? '',
                    'student_section' => $row->student_section ?? 'N/A',
                    'student_grade' => $row->student_grade ?? '',
                    'status' => 'in_progress',
                    'current_question' => max(1, (int) $row->current_question),
                    'answered_count' => $answered,
                    'total_questions' => $totalQ,
                    'progress_percentage' => $progressPct,
                    'current_score' => (int) $row->current_score,
                    'max_score' => max(1, (int) $row->max_score),
                    'cheating_attempts_count' => (int) ($row->cheating_attempts_count ?? 0),
                    'time_remaining_seconds' => $row->time_remaining_seconds !== null ? (int) $row->time_remaining_seconds : null,
                    'answers' => $liveAnswers,
                    'question_order' => $questionOrder,
                    'cursor_x' => $cursorX,
                    'cursor_y' => $cursorY,
                    'cursor_trail' => $cursorTrail,
                    'hovered_element' => $hoveredElement,
                    'scroll_y_pct' => $scrollYPct,
                    'device_label' => $deviceLabel,
                    'viewport_width' => $viewportWidth,
                    'viewport_height' => $viewportHeight,
                    'is_fullscreen' => $isFullscreen,
                    'is_blocked' => $isBlocked,
                    'interruption_title' => $interruptionTitle,
                    'ip_address' => $ipAddress,
                    'started_at' => $row->started_at,
                    'last_active_at' => $row->last_active_at,
                ];
            }

            return $result;
        } catch (\Throwable) {
            return [];
        }
    }

    private function ensureStudentQuizAccess(User $student, Quiz $quiz): void
    {
        abort_unless($quiz->is_published, 404, 'Quiz not found or not published.');
        abort_unless($this->isStudentEligible($student, $quiz), 403, 'This quiz is not assigned to your section or account.');
    }

    private function isStudentEligible(User $student, Quiz $quiz): bool
    {
        // Enforce Academic Department Data Isolation (e.g. CIT quizzes only visible to CIT students)
        $quizDept = $quiz->department ?: config('lms.default_department', 'CIT');
        $studentDept = $student->departmentCode();
        if (strtoupper($quizDept) !== strtoupper($studentDept)) {
            return false;
        }

        // Enforce Teacher Handled Year Level Isolation (e.g. a 1st Year teacher's quizzes are only visible to 1st Year students)
        $teacher = $quiz->relationLoaded('teacher')
            ? $quiz->teacher
            : $quiz->teacher()->select(['id', 'grade', 'section', 'role'])->first();
        $teacherYearLevel = $teacher?->yearLevelLabel();
        if ($teacherYearLevel !== null) {
            $studentYearLevel = $student->yearLevelLabel();
            if ($studentYearLevel === null || strcasecmp($teacherYearLevel, $studentYearLevel) !== 0) {
                return false;
            }
        }

        $targetType = $quiz->target_type ?? 'all';
        if ($targetType === 'all') {
            return true;
        }

        if ($targetType === 'section') {
            $sections = $quiz->target_sections ?? [];
            if (empty($sections)) {
                return true;
            }
            $studentSection = (string) $student->section;
            $studentGradeSection = $student->grade ? "Grade {$student->grade} - {$student->section}" : $student->section;
            $studentGradeSectionAlt = $student->grade ? "{$student->grade} - {$student->section}" : $student->section;

            return in_array($studentSection, $sections, true)
                || in_array($studentGradeSection, $sections, true)
                || in_array($studentGradeSectionAlt, $sections, true);
        }

        if ($targetType === 'individual') {
            $studentIds = array_map('intval', $quiz->target_student_ids ?? []);
            if (empty($studentIds)) {
                return true;
            }
            return in_array((int) $student->id, $studentIds, true);
        }

        return true;
    }

    private function requireRole(Request $request, string $role): void
    {
        $userRole = $request->user()?->role;
        $matches = ($userRole === $role);
        if ($role === 'principal' && $userRole === 'dean') $matches = true;
        if ($role === 'dean' && $userRole === 'principal') $matches = true;
        if ($userRole === 'developer') $matches = true;

        abort_unless($matches, 403, 'Your account does not have access to this area.');
    }


    /**
     * Extract PDF filename, readable text, and base64 data from either multipart file upload or JSON payload.
     *
     * @param array<string, mixed> $input
     * @return array{name: ?string, text: ?string, base64: ?string}
     */
    private function extractPdfInput(Request $request, array $input): array
    {
        $name = isset($input['pdf_name']) && is_string($input['pdf_name']) && trim($input['pdf_name']) !== ''
            ? trim($input['pdf_name'])
            : null;
        $rawText = isset($input['pdf_text']) && is_string($input['pdf_text']) && trim($input['pdf_text']) !== ''
            ? trim($input['pdf_text'])
            : null;
        $base64 = isset($input['pdf_base64']) && is_string($input['pdf_base64']) && trim($input['pdf_base64']) !== ''
            ? trim($input['pdf_base64'])
            : null;

        if ($base64 !== null) {
            $base64 = preg_replace('/^data:application\/pdf;base64,/i', '', $base64) ?? '';
            $base64 = preg_replace('/\s+/', '', $base64) ?: null;
        }

        // Sanitize any client-side extracted text so binary/encoding fragments never pollute generation
        $cleanClientSentences = $rawText !== null ? $this->ai->extractCleanSentences($rawText) : [];
        $text = $cleanClientSentences !== [] ? implode(' ', $cleanClientSentences) : null;

        $file = $request->file('pdf') ?? $request->file('pdf_file');
        if ($file && $file->isValid()) {
            $name = $name ?: $file->getClientOriginalName();
            $binary = @file_get_contents($file->getRealPath());
            if (is_string($binary) && $binary !== '') {
                $base64 = $base64 ?: base64_encode($binary);
                $extracted = $this->ai->extractTextFromPdfBinary($binary);
                if ($extracted !== '') {
                    $text = $text ? ($text."\n".$extracted) : $extracted;
                }
            }
        } elseif ($base64 !== null && strlen($base64) <= 12_000_000) {
            $binary = @base64_decode($base64, true);
            if (is_string($binary) && $binary !== '') {
                $extracted = $this->ai->extractTextFromPdfBinary($binary);
                if ($extracted !== '') {
                    $text = $text ? ($text."\n".$extracted) : $extracted;
                }
            }
        }

        if ($text !== null) {
            $verifiedSentences = $this->ai->extractCleanSentences($text);
            $text = $verifiedSentences !== [] ? implode(' ', $verifiedSentences) : null;
        }

        return [
            'name' => $name,
            'text' => $text,
            'base64' => $base64,
        ];
    }

    /**
     * Automatically repairs any previously saved quiz whose questions or options
     * contain compressed PDF binary stream noise (e.g. "\$ MW _ Z r lKEfv...")
     * or whose answers are all stuck on Option A (correct_index === 0).
     */
    private function repairQuizQuestionsIfNeeded(Quiz $quiz): void
    {
        try {
            $this->ensurePdfColumns();
            $questions = is_array($quiz->questions) ? $quiz->questions : [];
            $dirty = false;

            if (empty($quiz->reference_pdf_name) && (!empty($quiz->reference_pdf_data) || !empty($quiz->reference_pdf_text)) && !empty($quiz->instructions)) {
                if (preg_match('/attached PDF handout \(([^)]+\.pdf)\)/i', (string) $quiz->instructions, $m)) {
                    $quiz->reference_pdf_name = trim($m[1]);
                    $dirty = true;
                }
            }

            if (!empty($quiz->reference_pdf_text)) {
                $cleanSentences = $this->ai->extractCleanSentences((string) $quiz->reference_pdf_text);
                $cleanText = $cleanSentences !== [] ? implode(' ', $cleanSentences) : null;
                if ($cleanText !== $quiz->reference_pdf_text) {
                    $quiz->reference_pdf_text = $cleanText;
                    $dirty = true;
                }
            }

            if ($this->ai->hasCorruptedQuestions($questions)) {
                $count = max(1, count($questions));
                $generated = $this->ai->generateQuiz(
                    (string) ($quiz->subject ?: 'General'),
                    (string) ($quiz->topic ?: $quiz->title ?: 'Course Material'),
                    $count,
                    'medium',
                    $quiz->reference_pdf_text,
                    $quiz->reference_pdf_data ?? null,
                    $quiz->reference_pdf_name ?? null,
                );
                $quiz->questions = $generated['questions'];
                $dirty = true;
            } elseif ($quiz->generated_by_ai && $this->ai->hasAllAnswersStuckOnFirstOption($questions)) {
                $quiz->questions = $this->ai->randomizeOptionsPreservingCorrectAnswer($questions);
                $dirty = true;
            }

            if ($dirty) {
                $quiz->save();
            }
        } catch (\Throwable) {
            // Non-blocking safeguard
        }
    }

    private function ensurePdfColumns(): bool
    {
        static $hasRequiredSchema = null;
        if ($hasRequiredSchema !== null) {
            return $hasRequiredSchema;
        }

        try {
            $hasRequiredSchema = Schema::hasTable('quiz_live_sessions')
                && Schema::hasColumn('quizzes', 'reference_pdf_name');

            return $hasRequiredSchema;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Aggregate question miss rates, competency mastery, section breakdown, mastery distribution,
     * priority at-risk students, and a remedial quiz draft payload for Teacher AI Teaching Insights.
     *
     * @param \Illuminate\Support\Collection<int, Quiz> $quizzes
     * @return array<string, mixed>
     */
    private function buildTeacherTelemetry($quizzes, ?string $handledYearLevel): array
    {
        $allAttempts = $quizzes->flatMap(fn (Quiz $quiz) => $quiz->attempts->map(
            fn (QuizAttempt $attempt) => ['quiz' => $quiz, 'attempt' => $attempt]
        ));

        $totalAttempts = $allAttempts->count();
        $uniqueStudents = $allAttempts->pluck('attempt.student_id')->unique()->count();
        $avgPercentage = $totalAttempts > 0
            ? round((float) $allAttempts->avg(fn (array $row) => (float) $row['attempt']->percentage), 1)
            : 0.0;
        $passCount = $allAttempts->filter(fn (array $row) => (float) $row['attempt']->percentage >= 75)->count();
        $flaggedAttempts = $allAttempts->filter(fn (array $row) => (int) ($row['attempt']->cheating_attempts_count ?? 0) > 0)->count();

        $proficientCount = $allAttempts->filter(fn (array $row) => (float) $row['attempt']->percentage >= 80)->count();
        $developingCount = $allAttempts->filter(fn (array $row) => (float) $row['attempt']->percentage >= 60 && (float) $row['attempt']->percentage < 80)->count();
        $atRiskCount = $allAttempts->filter(fn (array $row) => (float) $row['attempt']->percentage < 60)->count();

        $pct = fn (int $n): float => $totalAttempts > 0 ? round(($n / $totalAttempts) * 100, 1) : 0.0;

        $questionStats = [];
        $competencyStats = [];
        $sectionBuckets = [];
        $studentBuckets = [];

        foreach ($allAttempts as $row) {
            /** @var Quiz $quiz */
            $quiz = $row['quiz'];
            /** @var QuizAttempt $attempt */
            $attempt = $row['attempt'];
            $student = $attempt->student;

            $sectionName = trim((string) ($student?->section ?: 'Unassigned Section'));
            $yearLabel = $student?->yearLevelLabel() ?: 'Unassigned';
            if (! isset($sectionBuckets[$sectionName])) {
                $sectionBuckets[$sectionName] = [
                    'section' => $sectionName,
                    'year_level' => $yearLabel,
                    'scores' => [],
                    'student_ids' => [],
                    'flagged_attempts' => 0,
                ];
            }
            $sectionBuckets[$sectionName]['scores'][] = (float) $attempt->percentage;
            $sectionBuckets[$sectionName]['student_ids'][$attempt->student_id] = true;
            if ((int) ($attempt->cheating_attempts_count ?? 0) > 0) {
                $sectionBuckets[$sectionName]['flagged_attempts']++;
            }

            $sid = (int) $attempt->student_id;
            if (! isset($studentBuckets[$sid])) {
                $studentBuckets[$sid] = [
                    'student_id' => $sid,
                    'name' => $student?->name ?? 'Unknown Student',
                    'lrn' => $student?->lrn,
                    'grade' => $student?->yearLevelLabel() ?? $student?->grade,
                    'section' => $sectionName,
                    'scores' => [],
                    'violations' => 0,
                    'latest_quiz_title' => $quiz->title,
                ];
            }
            $studentBuckets[$sid]['scores'][] = (float) $attempt->percentage;
            $studentBuckets[$sid]['violations'] += (int) ($attempt->cheating_attempts_count ?? 0);

            $answers = is_array($attempt->answers) ? $attempt->answers : [];
            $questions = is_array($quiz->questions) ? $quiz->questions : [];

            foreach ($questions as $index => $question) {
                if (! is_array($question)) {
                    continue;
                }
                $eval = $this->evaluateQuestionAnswer($question, $answers[$index] ?? null);
                $skillName = trim((string) ($question['skill'] ?? '')) ?: trim((string) ($quiz->topic ?: $quiz->subject));
                $compKey = strtolower($quiz->subject . '::' . $skillName);

                if (! isset($competencyStats[$compKey])) {
                    $competencyStats[$compKey] = [
                        'competency' => $skillName,
                        'subject' => (string) $quiz->subject,
                        'questions_answered' => 0,
                        'correct_count' => 0,
                        'missed_count' => 0,
                    ];
                }
                $competencyStats[$compKey]['questions_answered']++;
                if ($eval['is_correct']) {
                    $competencyStats[$compKey]['correct_count']++;
                } else {
                    $competencyStats[$compKey]['missed_count']++;
                }

                $qKey = $quiz->id . ':' . $index;
                if (! isset($questionStats[$qKey])) {
                    $questionStats[$qKey] = [
                        'quiz_id' => $quiz->id,
                        'quiz_title' => $quiz->title,
                        'subject' => $quiz->subject,
                        'question_index' => (int) $index + 1,
                        'prompt' => Str::limit((string) ($question['prompt'] ?? 'Question ' . ((int) $index + 1)), 160),
                        'skill' => $skillName,
                        'attempts' => 0,
                        'missed_count' => 0,
                        'wrong_counts' => [],
                    ];
                }
                $questionStats[$qKey]['attempts']++;
                if (! $eval['is_correct']) {
                    $questionStats[$qKey]['missed_count']++;
                    $wrongLabel = $this->formatWrongAnswerLabel($question, $eval['normalized_answer']);
                    $questionStats[$qKey]['wrong_counts'][$wrongLabel] = ($questionStats[$qKey]['wrong_counts'][$wrongLabel] ?? 0) + 1;
                }
            }
        }

        $missedQuestions = collect($questionStats)
            ->filter(fn (array $q) => $q['missed_count'] > 0 && $q['attempts'] > 0)
            ->map(function (array $q): array {
                arsort($q['wrong_counts']);
                $topWrong = array_key_first($q['wrong_counts']);
                $missRate = round(($q['missed_count'] / $q['attempts']) * 100, 1);
                return [
                    'quiz_id' => $q['quiz_id'],
                    'quiz_title' => $q['quiz_title'],
                    'subject' => $q['subject'],
                    'question_index' => $q['question_index'],
                    'prompt' => $q['prompt'],
                    'skill' => $q['skill'],
                    'attempts' => $q['attempts'],
                    'missed_count' => $q['missed_count'],
                    'miss_rate' => $missRate,
                    'most_common_wrong_answer' => $topWrong,
                ];
            })
            ->sortByDesc(fn (array $q) => [$q['miss_rate'], $q['missed_count']])
            ->take(6)
            ->values()
            ->all();

        $weakCompetencies = collect($competencyStats)
            ->filter(fn (array $c) => $c['questions_answered'] > 0)
            ->map(function (array $c): array {
                $accuracy = round(($c['correct_count'] / $c['questions_answered']) * 100, 1);
                $missRate = round(100 - $accuracy, 1);
                return [
                    'competency' => $c['competency'],
                    'subject' => $c['subject'],
                    'questions_answered' => $c['questions_answered'],
                    'correct_count' => $c['correct_count'],
                    'missed_count' => $c['missed_count'],
                    'accuracy' => $accuracy,
                    'miss_rate' => $missRate,
                    'status' => $accuracy < 55 ? 'critical' : ($accuracy < 75 ? 'needs_review' : 'mastered'),
                ];
            })
            ->sortBy(fn (array $c) => [$c['accuracy'], -$c['missed_count']])
            ->take(6)
            ->values()
            ->all();

        $sectionBreakdown = collect($sectionBuckets)
            ->map(function (array $b): array {
                $avg = count($b['scores']) > 0 ? round(array_sum($b['scores']) / count($b['scores']), 1) : 0.0;
                return [
                    'section' => $b['section'],
                    'year_level' => $b['year_level'],
                    'attempts_count' => count($b['scores']),
                    'students_count' => count($b['student_ids']),
                    'average_percentage' => $avg,
                    'flagged_attempts' => $b['flagged_attempts'],
                    'status' => $avg >= 80 ? 'strong' : ($avg >= 65 ? 'developing' : 'needs_attention'),
                ];
            })
            ->sortBy('average_percentage')
            ->values()
            ->all();

        $atRiskStudents = collect($studentBuckets)
            ->map(function (array $s): array {
                $avg = count($s['scores']) > 0 ? round(array_sum($s['scores']) / count($s['scores']), 1) : 0.0;
                return [
                    'student_id' => $s['student_id'],
                    'name' => $s['name'],
                    'lrn' => $s['lrn'],
                    'grade' => $s['grade'],
                    'section' => $s['section'],
                    'average_percentage' => $avg,
                    'attempts_count' => count($s['scores']),
                    'latest_quiz_title' => $s['latest_quiz_title'],
                    'violations' => $s['violations'],
                    'priority' => ($avg < 60 || $s['violations'] >= 2) ? 'high' : 'medium',
                ];
            })
            ->filter(fn (array $s) => $s['average_percentage'] < 75 || $s['violations'] >= 2)
            ->sortBy(fn (array $s) => [$s['average_percentage'], -$s['violations']])
            ->take(8)
            ->values()
            ->all();

        $weakestComp = $weakCompetencies[0] ?? null;
        $fallbackQuiz = $quizzes->first();
        $remedialDraft = ($weakestComp || $fallbackQuiz) ? [
            'subject' => $weakestComp['subject'] ?? ($fallbackQuiz?->subject ?? 'General IT'),
            'topic' => $weakestComp ? "Remedial Practice: {$weakestComp['competency']}" : "Remedial Review: " . ($fallbackQuiz?->topic ?? 'Core Concepts'),
            'difficulty' => $avgPercentage < 55 ? 'easy' : 'medium',
            'count' => 5,
            'target_section' => ($sectionBreakdown[0]['average_percentage'] ?? 100) < 70 ? $sectionBreakdown[0]['section'] : null,
            'reason' => $weakestComp
                ? "Auto-targeted from {$weakestComp['competency']} ({$weakestComp['miss_rate']}% miss rate across {$weakestComp['questions_answered']} responses)."
                : 'Quick formative check to reinforce core topic mastery.',
        ] : null;

        return [
            'summary' => [
                'quiz_count' => $quizzes->count(),
                'published_count' => $quizzes->where('is_published', true)->count(),
                'total_attempts' => $totalAttempts,
                'unique_students' => $uniqueStudents,
                'average_percentage' => $avgPercentage,
                'pass_rate' => $pct($passCount),
                'at_risk_count' => $atRiskCount,
                'flagged_attempts' => $flaggedAttempts,
                'handled_year_level' => $handledYearLevel,
            ],
            'mastery_bands' => [
                'proficient' => ['count' => $proficientCount, 'pct' => $pct($proficientCount)],
                'developing' => ['count' => $developingCount, 'pct' => $pct($developingCount)],
                'at_risk' => ['count' => $atRiskCount, 'pct' => $pct($atRiskCount)],
            ],
            'missed_questions' => $missedQuestions,
            'weak_competencies' => $weakCompetencies,
            'section_breakdown' => $sectionBreakdown,
            'at_risk_students' => $atRiskStudents,
            'remedial_draft' => $remedialDraft,
        ];
    }

    /** @param array<string, mixed> $question */
    private function formatWrongAnswerLabel(array $question, mixed $normalizedAnswer): string
    {
        $type = (string) ($question['type'] ?? 'multiple_choice');
        $options = is_array($question['options'] ?? null) ? $question['options'] : [];

        if ($type === 'multiple_answer' && is_array($normalizedAnswer)) {
            if ($normalizedAnswer === []) {
                return '(Unanswered)';
            }
            $labels = array_map(function (int $idx) use ($options): string {
                $letter = chr(65 + $idx);
                $text = isset($options[$idx]) ? Str::limit((string) $options[$idx], 28) : '';
                return $text !== '' ? "{$letter}: {$text}" : "Option {$letter}";
            }, $normalizedAnswer);

            return Str::limit(implode(', ', $labels), 55);
        }

        if (in_array($type, ['identification', 'essay'], true)) {
            $text = trim((string) $normalizedAnswer);
            return $text !== '' ? Str::limit($text, 45) : '(Blank)';
        }

        $idx = is_numeric($normalizedAnswer) ? (int) $normalizedAnswer : -1;
        if ($idx < 0) {
            return '(Unanswered)';
        }
        $letter = chr(65 + $idx);
        $optText = isset($options[$idx]) ? Str::limit((string) $options[$idx], 42) : '';

        return $optText !== '' ? "{$letter}: {$optText}" : "Option {$letter}";
    }

    /** @return array<string, mixed> */
    private function teacherQuizPayload(Quiz $quiz): array
    {
        $cleanPdfText = !empty($quiz->reference_pdf_text)
            ? implode(' ', $this->ai->extractCleanSentences((string) $quiz->reference_pdf_text))
            : null;
        $teacher = $quiz->relationLoaded('teacher') ? $quiz->teacher : null;

        return [
            'id' => $quiz->id,
            'title' => $quiz->title,
            'subject' => $quiz->subject,
            'topic' => $quiz->topic,
            'instructions' => $quiz->instructions,
            'reference_pdf_name' => $quiz->reference_pdf_name ?? null,
            'reference_pdf_text' => $cleanPdfText ?: null,
            'has_pdf_data' => !empty($quiz->reference_pdf_data),
            'question_count' => count($quiz->questions ?? []),
            'is_published' => (bool) $quiz->is_published,
            'allow_review' => (bool) $quiz->allow_review,
            'quiz_type' => ($quiz->quiz_type ?? 'formative') === 'summative' ? 'summative' : 'formative',
            'generated_by_ai' => (bool) $quiz->generated_by_ai,
            'target_type' => $quiz->target_type ?? 'all',
            'target_sections' => $quiz->target_sections ?? [],
            'target_student_ids' => $quiz->target_student_ids ?? [],
            'time_limit_minutes' => $quiz->time_limit_minutes ?? 15,
            'due_at' => $quiz->due_at?->toIso8601String(),
            'is_closed' => $quiz->isPastDue(),
            'deleted_at' => $quiz->deleted_at?->toIso8601String(),
            'shuffle_questions' => (bool) ($quiz->shuffle_questions ?? false),
            'teacher_grade' => $teacher?->yearLevelLabel(),
            'attempts_count' => $quiz->attempts_count ?? 0,
            'average' => round((float) ($quiz->attempts_avg_percentage ?? 0), 1),
            'questions' => $quiz->questions ?? [],
        ];
    }

    private function hasDueAndTrashColumns(): bool
    {
        static $hasColumns = null;
        if ($hasColumns === true) {
            return true;
        }

        try {
            $hasColumns = Schema::hasColumn('quizzes', 'due_at')
                && Schema::hasColumn('quizzes', 'deleted_at');

            return $hasColumns;
        } catch (\Throwable) {
            return false;
        }
    }

    private function parseDueAt(mixed $value): ?Carbon
    {
        if ($value === null) {
            return null;
        }

        $raw = trim((string) $value);
        if ($raw === '') {
            return null;
        }

        try {
            return Carbon::parse($raw)->setTimezone((string) config('app.timezone', 'Asia/Manila'));
        } catch (\Throwable) {
            return null;
        }
    }

    private function parseRequiredDueAt(mixed $value): Carbon
    {
        $parsed = $this->parseDueAt($value);
        if ($parsed === null) {
            throw ValidationException::withMessages([
                'due_at' => ['Please enter a valid Due Date & Time.'],
            ]);
        }

        return $parsed;
    }

    private function parseRequiredFutureDueAt(mixed $value): Carbon
    {
        $parsed = $this->parseRequiredDueAt($value);
        if ($parsed->lte(Carbon::now())) {
            throw ValidationException::withMessages([
                'due_at' => ['Due Date & Time must be in the future. Previous dates and past times cannot be selected.'],
            ]);
        }

        return $parsed;
    }

    /**
     * Normalize a validated due_at input in-place when schema columns are present,
     * rejecting past deadlines unless explicitly keeping an already-published quiz's unchanged deadline.
     *
     * @param array<string, mixed> $input
     */
    private function applyNormalizedDueAt(
        array &$input,
        ?Quiz $quiz = null,
        bool $requireFuture = true,
        bool $allowUnchangedExisting = false
    ): void {
        if (! array_key_exists('due_at', $input)) {
            return;
        }
        if ($this->hasDueAndTrashColumns() && $input['due_at'] !== null && trim((string) $input['due_at']) !== '') {
            $parsed = $this->parseRequiredDueAt($input['due_at']);
            $matchesExisting = $allowUnchangedExisting
                && $quiz !== null
                && $quiz->due_at !== null
                && $parsed->isSameMinute($quiz->due_at);

            if ($requireFuture && ! $matchesExisting && $parsed->lte(Carbon::now())) {
                throw ValidationException::withMessages([
                    'due_at' => ['Due Date & Time must be in the future. Previous dates and past times cannot be selected.'],
                ]);
            }

            $input['due_at'] = $matchesExisting ? $quiz->due_at : $parsed;
            return;
        }
        unset($input['due_at']);
    }

    /**
     * Ensure the quiz's resulting deadline (updated or carried over) is strictly in the future.
     *
     * @param array<string, mixed> $input
     */
    private function assertEffectiveFutureDueAt(Quiz $quiz, array $input): void
    {
        if (! $this->hasDueAndTrashColumns()) {
            return;
        }

        $effectiveDueAt = $input['due_at'] ?? $quiz->due_at;
        if ($effectiveDueAt === null || $effectiveDueAt->lte(Carbon::now())) {
            throw ValidationException::withMessages([
                'due_at' => ['Due Date & Time must be in the future. Previous dates and past times cannot be selected.'],
            ]);
        }
    }

    private function closedQuizMessage(Quiz $quiz): string
    {
        if ($quiz->due_at) {
            $formatted = $quiz->due_at->copy()
                ->setTimezone((string) config('app.timezone', 'Asia/Manila'))
                ->format('M j, Y g:i A');

            return "This quiz closed on {$formatted} because the assigned due date has passed.";
        }

        return 'This quiz is closed because its assigned due date has passed.';
    }

    /**
     * Normalize a course/subject label so variations in separators (-, •, —)
     * or legacy year-level prefixes resolve to the same course bucket.
     */
    private function normalizeCourseKey(string $subject): string
    {
        $clean = preg_replace('/^\[[^\]]+\]\s*/u', '', trim($subject)) ?? trim($subject);
        $clean = preg_replace('/^([A-Za-z][A-Za-z0-9\s\/]{1,18}?)\s*(?:•|—|–|-)\s+(.+)$/u', '$1 • $2', $clean) ?? $clean;
        $clean = preg_replace('/\s+/u', ' ', $clean) ?? $clean;

        return mb_strtolower(trim($clean), 'UTF-8');
    }

    /**
     * Resolve the next available sequential quiz title within the same course for a teacher.
     *
     * - When $rawTitle is blank/null, generates "Quiz 1", "Quiz 2", "Quiz 3", etc.
     * - When duplicating or when a title collision exists in the same course,
     *   identifies the base name (e.g. "Quiz" from "Quiz 1", or "Midterm Examination" from "Midterm Examination")
     *   and assigns the lowest available sequential number (handling deleted quiz numbers properly).
     */
    private function resolveSequentialQuizTitle(
        int $teacherId,
        string $subject,
        ?string $rawTitle,
        bool $isDuplication = false,
        ?int $excludeQuizId = null
    ): string {
        $courseKey = $this->normalizeCourseKey($subject);

        $query = Quiz::query()->where('teacher_id', $teacherId);
        if ($excludeQuizId !== null) {
            $query->where('id', '!=', $excludeQuizId);
        }

        $courseQuizzes = $query
            ->lockForUpdate()
            ->get(['id', 'title', 'subject'])
            ->filter(fn (Quiz $q) => $this->normalizeCourseKey((string) $q->subject) === $courseKey);

        $takenLower = [];
        foreach ($courseQuizzes as $q) {
            $t = mb_strtolower(trim((string) $q->title), 'UTF-8');
            if ($t !== '') {
                $takenLower[$t] = true;
            }
        }

        $trimmed = trim((string) ($rawTitle ?? ''));
        if ($trimmed === '') {
            $base = 'Quiz';
            $alwaysNumbered = true;
        } else {
            // Strip any legacy "(Copy)" or "(Copy N)" suffix before extracting sequential number
            $cleaned = preg_replace('/\s*\((?:copy(?:\s+\d+)?)\)\s*$/iu', '', $trimmed) ?? $trimmed;
            $cleaned = trim($cleaned);

            if (preg_match('/^(.*?\S)\s+(\d+)$/u', $cleaned, $matches)) {
                $base = trim($matches[1]);
                $alwaysNumbered = true;
            } else {
                $base = $cleaned !== '' ? $cleaned : 'Quiz';
                $alwaysNumbered = (strcasecmp($base, 'Quiz') === 0);
            }
        }

        // If creating a quiz with a specific title (e.g. "Quiz 3" or "Midterm Examination") and not duplicating,
        // preserve the exact title if it is not yet used in this course.
        if (! $isDuplication && $trimmed !== '') {
            $exactLower = mb_strtolower($trimmed, 'UTF-8');
            if (! isset($takenLower[$exactLower])) {
                return $trimmed;
            }
        }

        // Find the next available sequential number (1, 2, 3, ...) in this course and naming group
        for ($n = 1; $n <= 9999; $n++) {
            $numberedCandidate = "{$base} {$n}";
            $numberedLower = mb_strtolower($numberedCandidate, 'UTF-8');
            $baseLower = mb_strtolower($base, 'UTF-8');

            if ($n === 1) {
                $isSlotOneTaken = isset($takenLower[$numberedLower]) || isset($takenLower[$baseLower]);
                if (! $isSlotOneTaken) {
                    return $alwaysNumbered ? $numberedCandidate : $base;
                }
                continue;
            }

            if (! isset($takenLower[$numberedLower])) {
                return $numberedCandidate;
            }
        }

        return "{$base} " . (count($takenLower) + 1);
    }
}
