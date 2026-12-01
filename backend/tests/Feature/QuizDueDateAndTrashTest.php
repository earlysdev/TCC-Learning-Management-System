<?php

namespace Tests\Feature;

use App\Models\Quiz;
use App\Models\QuizAttempt;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class QuizDueDateAndTrashTest extends TestCase
{
    use RefreshDatabase;

    private User $teacher;
    private User $student;

    protected function setUp(): void
    {
        parent::setUp();

        $this->teacher = User::factory()->create([
            'role' => 'teacher',
            'department' => 'CIT',
            'grade' => '1st Year',
            'status' => 'active',
        ]);

        $this->student = User::factory()->create([
            'role' => 'student',
            'department' => 'CIT',
            'grade' => '1st Year',
            'section' => 'Block - 1A',
            'status' => 'active',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_teacher_can_assign_due_date_and_quiz_closes_at_exact_deadline_for_students(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 1, 10, 0, 0, 'Asia/Manila'));
        $dueIso = Carbon::create(2026, 12, 1, 11, 0, 0, 'Asia/Manila')->toIso8601String();

        $createRes = $this->actingAs($this->teacher)->postJson('/api/teacher/quizzes', [
            'title' => 'Midterm Networks Quiz',
            'subject' => 'IT 101 • Networking',
            'topic' => 'TCP/IP Model',
            'due_at' => $dueIso,
            'questions' => [
                [
                    'type' => 'multiple_choice',
                    'prompt' => 'Which protocol provides reliable ordered byte delivery?',
                    'options' => ['TCP', 'UDP', 'ICMP', 'ARP'],
                    'correct_index' => 0,
                    'points' => 1,
                ],
            ],
        ])->assertStatus(201);

        $quizId = $createRes->json('quiz.id');
        $this->assertNotNull($createRes->json('quiz.due_at'));
        $this->assertFalse($createRes->json('quiz.is_closed'));

        $this->actingAs($this->teacher)->patchJson("/api/teacher/quizzes/{$quizId}/publish", [
            'is_published' => true,
            'due_at' => $dueIso,
        ])->assertStatus(200);

        // Before due date (10:30 AM): student sees quiz open and can fetch it
        Carbon::setTestNow(Carbon::create(2026, 12, 1, 10, 30, 0, 'Asia/Manila'));
        $this->actingAs($this->student)
            ->getJson('/api/student/quizzes')
            ->assertStatus(200)
            ->assertJsonPath('quizzes.0.is_closed', false);

        // Another student in same section tests pre-due fetch + submit
        $earlyStudent = User::factory()->create([
            'role' => 'student',
            'department' => 'CIT',
            'grade' => '1st Year',
            'section' => 'Block - 1A',
            'status' => 'active',
        ]);
        $this->actingAs($earlyStudent)->getJson("/api/student/quizzes/{$quizId}")->assertStatus(200);
        $this->actingAs($earlyStudent)->postJson("/api/student/quizzes/{$quizId}/submit", [
            'answers' => [0],
        ])->assertStatus(201);

        // Exact due date reached (11:00 AM): closed for students who have not attempted
        Carbon::setTestNow(Carbon::create(2026, 12, 1, 11, 0, 0, 'Asia/Manila'));

        $this->actingAs($this->student)
            ->getJson('/api/student/quizzes')
            ->assertStatus(200)
            ->assertJsonPath('quizzes.0.is_closed', true);

        $this->actingAs($this->student)
            ->getJson("/api/student/quizzes/{$quizId}")
            ->assertStatus(403)
            ->assertJsonPath('is_closed', true);

        $this->actingAs($this->student)
            ->postJson("/api/student/quizzes/{$quizId}/submit", [
                'answers' => [0],
            ])
            ->assertStatus(403)
            ->assertJsonPath('is_closed', true);

        // Early student who already submitted can still view their completed result & score
        $this->actingAs($earlyStudent)
            ->getJson("/api/student/quizzes/{$quizId}")
            ->assertStatus(200)
            ->assertJsonPath('attempt.score', 1);
    }

    public function test_soft_deleting_quiz_moves_it_to_deleted_quizzes_preserves_attempts_and_restores_cleanly(): void
    {
        $createRes = $this->actingAs($this->teacher)->postJson('/api/teacher/quizzes', [
            'title' => 'Quiz 1',
            'subject' => 'CS 101 • Computing',
            'topic' => 'Binary Representation',
            'due_at' => now()->addDays(2)->toIso8601String(),
            'questions' => [
                [
                    'type' => 'true_false',
                    'prompt' => 'Binary base-2 uses only digits 0 and 1.',
                    'options' => ['True', 'False'],
                    'correct_index' => 0,
                    'points' => 1,
                ],
            ],
        ])->assertStatus(201);

        $quizId = $createRes->json('quiz.id');

        $this->actingAs($this->teacher)->patchJson("/api/teacher/quizzes/{$quizId}/publish", [
            'is_published' => true,
        ])->assertStatus(200);

        $this->actingAs($this->student)->postJson("/api/student/quizzes/{$quizId}/submit", [
            'answers' => [0],
        ])->assertStatus(201);

        // Soft delete quiz
        $this->actingAs($this->teacher)
            ->deleteJson("/api/teacher/quizzes/{$quizId}")
            ->assertStatus(200);

        // Quiz is moved to Deleted Quizzes and unpublished, while attempts stay intact
        $dashAfterDelete = $this->actingAs($this->teacher)
            ->getJson('/api/teacher/dashboard')
            ->assertStatus(200);

        $this->assertCount(0, $dashAfterDelete->json('quizzes'));
        $this->assertCount(1, $dashAfterDelete->json('deleted_quizzes'));
        $this->assertSame($quizId, $dashAfterDelete->json('deleted_quizzes.0.id'));
        $this->assertEquals(1, QuizAttempt::where('quiz_id', $quizId)->count());

        // Student can no longer see the deleted quiz
        $this->actingAs($this->student)
            ->getJson('/api/student/quizzes')
            ->assertStatus(200)
            ->assertJsonCount(0, 'quizzes');

        // Teacher retrieves deleted quiz
        $restoreRes = $this->actingAs($this->teacher)
            ->postJson("/api/teacher/quizzes/{$quizId}/restore")
            ->assertStatus(200);

        $this->assertSame($quizId, $restoreRes->json('quiz.id'));
        $this->assertFalse($restoreRes->json('quiz.is_published'));
        $this->assertSame(1, $restoreRes->json('quiz.attempts_count'));

        // Delete again and permanently erase
        $this->actingAs($this->teacher)->deleteJson("/api/teacher/quizzes/{$quizId}")->assertStatus(200);
        $this->actingAs($this->teacher)->deleteJson("/api/teacher/quizzes/{$quizId}/force")->assertStatus(200);

        $this->assertNull(Quiz::withTrashed()->find($quizId));
        $this->assertEquals(0, QuizAttempt::where('quiz_id', $quizId)->count());
        if (Schema::hasTable('quiz_live_sessions')) {
            $this->assertEquals(0, DB::table('quiz_live_sessions')->where('quiz_id', $quizId)->count());
        }
    }

    public function test_restoring_deleted_quiz_resolves_title_collision_if_number_was_reclaimed(): void
    {
        $q1 = $this->actingAs($this->teacher)->postJson('/api/teacher/quizzes', [
            'title' => 'Quiz 1',
            'subject' => 'IT 102 • Programming',
            'topic' => 'Loops',
            'due_at' => now()->addDays(2)->toIso8601String(),
            'questions' => [['type' => 'identification', 'prompt' => 'Keyword to exit loop early?', 'correct_answer' => 'break', 'points' => 1]],
        ])->assertStatus(201)->json('quiz.id');

        $q2 = $this->actingAs($this->teacher)->postJson('/api/teacher/quizzes', [
            'title' => 'Quiz 2',
            'subject' => 'IT 102 • Programming',
            'topic' => 'Arrays',
            'due_at' => now()->addDays(2)->toIso8601String(),
            'questions' => [['type' => 'identification', 'prompt' => 'First zero-based array index?', 'correct_answer' => '0', 'points' => 1]],
        ])->assertStatus(201)->json('quiz.id');

        // Delete Quiz 2, then duplicate Quiz 1 so duplicate reclaims "Quiz 2"
        $this->actingAs($this->teacher)->deleteJson("/api/teacher/quizzes/{$q2}")->assertStatus(200);
        $dup = $this->actingAs($this->teacher)->postJson("/api/teacher/quizzes/{$q1}/duplicate")->assertStatus(201);
        $this->assertSame('Quiz 2', $dup->json('quiz.title'));
        $this->assertNotNull($dup->json('quiz.due_at'));

        // Restoring original Quiz 2 safely increments to Quiz 3 without colliding
        $restoreRes = $this->actingAs($this->teacher)->postJson("/api/teacher/quizzes/{$q2}/restore")->assertStatus(200);
        $this->assertSame('Quiz 3', $restoreRes->json('quiz.title'));
    }

    public function test_grace_window_allows_started_attempt_within_60s_rejects_after_and_blocks_other_teacher_restore(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 1, 13, 50, 0, 'Asia/Manila'));
        $dueIso = Carbon::create(2026, 12, 1, 14, 0, 0, 'Asia/Manila')->toIso8601String();

        $quizId = $this->actingAs($this->teacher)->postJson('/api/teacher/quizzes', [
            'title' => 'Grace Window Quiz',
            'subject' => 'IT 101 • Computing',
            'topic' => 'Security',
            'due_at' => $dueIso,
            'questions' => [['type' => 'true_false', 'prompt' => 'TLS encrypts transport traffic.', 'options' => ['True', 'False'], 'correct_index' => 0]],
        ])->assertStatus(201)->json('quiz.id');

        $this->actingAs($this->teacher)->patchJson("/api/teacher/quizzes/{$quizId}/publish", [
            'is_published' => true,
            'due_at' => $dueIso,
        ])->assertStatus(200);

        $lateButStarted = User::factory()->create([
            'role' => 'student',
            'department' => 'CIT',
            'grade' => '1st Year',
            'section' => 'Block - 1A',
            'status' => 'active',
        ]);

        // Both students open before due_at so live sessions exist with started_at < due_at
        $this->actingAs($this->student)->getJson("/api/student/quizzes/{$quizId}")->assertStatus(200);
        $this->actingAs($lateButStarted)->getJson("/api/student/quizzes/{$quizId}")->assertStatus(200);

        // 30 seconds past due_at: active started session succeeds within 60s grace
        Carbon::setTestNow(Carbon::create(2026, 12, 1, 14, 0, 30, 'Asia/Manila'));
        $this->actingAs($this->student)->postJson("/api/student/quizzes/{$quizId}/submit", ['answers' => [0]])->assertStatus(201);

        // 65 seconds past due_at: grace expired, even started session is rejected 403
        Carbon::setTestNow(Carbon::create(2026, 12, 1, 14, 1, 5, 'Asia/Manila'));
        $this->actingAs($lateButStarted)->postJson("/api/student/quizzes/{$quizId}/submit", ['answers' => [0]])->assertStatus(403);

        // Soft delete and verify another teacher receives 403 on restore/force-delete
        $otherTeacher = User::factory()->create([
            'role' => 'teacher',
            'department' => 'CIT',
            'grade' => '1st Year',
            'status' => 'active',
        ]);
        $this->actingAs($this->teacher)->deleteJson("/api/teacher/quizzes/{$quizId}")->assertStatus(200);
        $this->actingAs($otherTeacher)->postJson("/api/teacher/quizzes/{$quizId}/restore")->assertStatus(403);
        $this->actingAs($otherTeacher)->deleteJson("/api/teacher/quizzes/{$quizId}/force")->assertStatus(403);
    }

    public function test_due_date_is_required_when_creating_generating_updating_or_publishing_quiz(): void
    {
        // 1. Creating a quiz without due_at fails validation
        $this->actingAs($this->teacher)->postJson('/api/teacher/quizzes', [
            'title' => 'Missing Deadline Quiz',
            'subject' => 'IT 101 • Computing',
            'topic' => 'Hardware',
            'count' => 3,
        ])->assertStatus(422)->assertJsonValidationErrors(['due_at']);

        // 2. Generating and saving (preview_only: false) without due_at fails validation
        $this->actingAs($this->teacher)->postJson('/api/teacher/quizzes/generate', [
            'preview_only' => false,
            'subject' => 'IT 101 • Computing',
            'topic' => 'Secure Data Storage',
            'type_counts' => ['multiple_choice' => 2],
        ])->assertStatus(422)->assertJsonValidationErrors(['due_at']);

        // 3. Question preview inside editor (preview_only: true) works without re-sending due_at
        $this->actingAs($this->teacher)->postJson('/api/teacher/quizzes/generate', [
            'preview_only' => true,
            'subject' => 'IT 101 • Computing',
            'topic' => 'Secure Data Storage',
            'type_counts' => ['multiple_choice' => 2],
        ])->assertStatus(200)->assertJsonCount(2, 'questions');

        // 4. Create valid quiz with due_at, then ensure clearing due_at on update or publish is rejected
        $dueIso = now()->addDays(3)->toIso8601String();
        $quizId = $this->actingAs($this->teacher)->postJson('/api/teacher/quizzes', [
            'title' => 'Required Deadline Quiz',
            'subject' => 'IT 101 • Computing',
            'topic' => 'Hardware',
            'due_at' => $dueIso,
            'questions' => [['type' => 'true_false', 'prompt' => 'RAM is volatile memory.', 'options' => ['True', 'False'], 'correct_index' => 0]],
        ])->assertStatus(201)->json('quiz.id');

        $this->actingAs($this->teacher)->patchJson("/api/teacher/quizzes/{$quizId}", [
            'due_at' => null,
        ])->assertStatus(422)->assertJsonValidationErrors(['due_at']);

        $this->actingAs($this->teacher)->patchJson("/api/teacher/quizzes/{$quizId}", [
            'due_at' => '',
        ])->assertStatus(422)->assertJsonValidationErrors(['due_at']);

        // Partial update without due_at succeeds when quiz already has one and preserves due_at
        $this->actingAs($this->teacher)->patchJson("/api/teacher/quizzes/{$quizId}", [
            'title' => 'Required Deadline Quiz Renamed',
        ])->assertStatus(200)->assertJsonPath('quiz.title', 'Required Deadline Quiz Renamed');
        $this->assertNotNull(Quiz::findOrFail($quizId)->due_at);

        $this->actingAs($this->teacher)->patchJson("/api/teacher/quizzes/{$quizId}/publish", [
            'is_published' => true,
            'due_at' => null,
        ])->assertStatus(422)->assertJsonValidationErrors(['due_at']);

        // 5. Legacy quiz without due_at cannot be updated or published until due_at is supplied
        $legacyQuiz = Quiz::create([
            'teacher_id' => $this->teacher->id,
            'department' => 'CIT',
            'title' => 'Legacy No Due Quiz',
            'subject' => 'IT 101 • Computing',
            'topic' => 'Legacy Topic',
            'questions' => [['type' => 'true_false', 'prompt' => 'CPU executes instructions.', 'options' => ['True', 'False'], 'correct_index' => 0]],
            'is_published' => false,
            'due_at' => null,
        ]);

        $this->actingAs($this->teacher)->patchJson("/api/teacher/quizzes/{$legacyQuiz->id}", [
            'title' => 'Updated Legacy Title',
        ])->assertStatus(422)->assertJsonValidationErrors(['due_at']);

        $this->actingAs($this->teacher)->patchJson("/api/teacher/quizzes/{$legacyQuiz->id}/publish", [
            'is_published' => true,
        ])->assertStatus(422)->assertJsonValidationErrors(['due_at']);

        // Providing due_at unlocks publishing cleanly, and unpublishing without due_at works
        $this->actingAs($this->teacher)->patchJson("/api/teacher/quizzes/{$legacyQuiz->id}/publish", [
            'is_published' => true,
            'due_at' => $dueIso,
        ])->assertStatus(200);

        $this->actingAs($this->teacher)->patchJson("/api/teacher/quizzes/{$legacyQuiz->id}/publish", [
            'is_published' => false,
        ])->assertStatus(200)->assertJsonPath('quiz.is_published', false);
    }

    public function test_previous_dates_and_past_times_are_rejected_on_create_generate_edit_and_publish(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 2, 10, 0, 0, 'Asia/Manila'));
        $yesterdayIso = Carbon::create(2026, 12, 1, 23, 59, 0, 'Asia/Manila')->toIso8601String();
        $earlierTodayIso = Carbon::create(2026, 12, 2, 9, 30, 0, 'Asia/Manila')->toIso8601String();
        $futureIso = Carbon::create(2026, 12, 2, 18, 0, 0, 'Asia/Manila')->toIso8601String();

        // 1. Create with yesterday's date or earlier time today fails 422
        $this->actingAs($this->teacher)->postJson('/api/teacher/quizzes', [
            'title' => 'Past Quiz',
            'subject' => 'IT 101 • Computing',
            'topic' => 'Hardware',
            'due_at' => $yesterdayIso,
            'count' => 2,
        ])->assertStatus(422)->assertJsonValidationErrors(['due_at']);

        $this->actingAs($this->teacher)->postJson('/api/teacher/quizzes', [
            'title' => 'Earlier Today Quiz',
            'subject' => 'IT 101 • Computing',
            'topic' => 'Hardware',
            'due_at' => $earlierTodayIso,
            'count' => 2,
        ])->assertStatus(422)->assertJsonValidationErrors(['due_at']);

        // Exact current timestamp boundary (lte vs lt) must also be rejected
        $nowExactIso = Carbon::create(2026, 12, 2, 10, 0, 0, 'Asia/Manila')->toIso8601String();
        $this->actingAs($this->teacher)->postJson('/api/teacher/quizzes', [
            'title' => 'Exact Now Quiz',
            'subject' => 'IT 101 • Computing',
            'topic' => 'Hardware',
            'due_at' => $nowExactIso,
            'count' => 2,
        ])->assertStatus(422)->assertJsonValidationErrors(['due_at']);

        // 2. Generate & save (preview_only: false) with past date fails 422
        $this->actingAs($this->teacher)->postJson('/api/teacher/quizzes/generate', [
            'preview_only' => false,
            'subject' => 'IT 101 • Computing',
            'topic' => 'Secure Data Storage',
            'due_at' => $yesterdayIso,
            'type_counts' => ['multiple_choice' => 2],
        ])->assertStatus(422)->assertJsonValidationErrors(['due_at']);

        // 3. Create valid quiz, then updating or publishing to a past date fails 422
        $quizId = $this->actingAs($this->teacher)->postJson('/api/teacher/quizzes', [
            'title' => 'Future Deadline Quiz',
            'subject' => 'IT 101 • Computing',
            'topic' => 'Hardware',
            'due_at' => $futureIso,
            'questions' => [['type' => 'true_false', 'prompt' => 'SSDs have no moving platters.', 'options' => ['True', 'False'], 'correct_index' => 0]],
        ])->assertStatus(201)->json('quiz.id');

        $this->actingAs($this->teacher)->patchJson("/api/teacher/quizzes/{$quizId}", [
            'due_at' => $yesterdayIso,
        ])->assertStatus(422)->assertJsonValidationErrors(['due_at']);

        $this->actingAs($this->teacher)->patchJson("/api/teacher/quizzes/{$quizId}/publish", [
            'is_published' => true,
            'due_at' => $yesterdayIso,
        ])->assertStatus(422)->assertJsonValidationErrors(['due_at']);

        // Publish with valid future deadline first
        $this->actingAs($this->teacher)->patchJson("/api/teacher/quizzes/{$quizId}/publish", [
            'is_published' => true,
            'due_at' => $futureIso,
        ])->assertStatus(200);

        // Advancing clock past deadline:
        Carbon::setTestNow(Carbon::create(2026, 12, 3, 8, 0, 0, 'Asia/Manila'));

        // A published closed quiz can still fix a typo when keeping its existing due_at,
        // while changing due_at to another past timestamp is rejected.
        $this->actingAs($this->teacher)->patchJson("/api/teacher/quizzes/{$quizId}", [
            'title' => 'Future Deadline Quiz Typo Fixed',
            'due_at' => $futureIso,
        ])->assertStatus(200)->assertJsonPath('quiz.title', 'Future Deadline Quiz Typo Fixed');

        $this->actingAs($this->teacher)->patchJson("/api/teacher/quizzes/{$quizId}", [
            'due_at' => $yesterdayIso,
        ])->assertStatus(422)->assertJsonValidationErrors(['due_at']);

        // Unpublish into draft: omitted or expired due_at cannot be saved on a draft or re-published
        $this->actingAs($this->teacher)->patchJson("/api/teacher/quizzes/{$quizId}/publish", [
            'is_published' => false,
        ])->assertStatus(200);

        $this->actingAs($this->teacher)->patchJson("/api/teacher/quizzes/{$quizId}", [
            'title' => 'Expired Draft Rename Should Fail',
        ])->assertStatus(422)->assertJsonValidationErrors(['due_at']);

        $this->actingAs($this->teacher)->patchJson("/api/teacher/quizzes/{$quizId}/publish", [
            'is_published' => true,
        ])->assertStatus(422)->assertJsonValidationErrors(['due_at']);

        // Updating draft with a new future deadline succeeds
        $nextWeekIso = Carbon::create(2026, 12, 10, 18, 0, 0, 'Asia/Manila')->toIso8601String();
        $this->actingAs($this->teacher)->patchJson("/api/teacher/quizzes/{$quizId}", [
            'title' => 'Updated Draft With Future Deadline',
            'due_at' => $nextWeekIso,
        ])->assertStatus(200);

        // Duplicating a quiz whose due_at is expired clears its past deadline
        Quiz::whereKey($quizId)->update(['due_at' => Carbon::create(2026, 12, 2, 18, 0, 0, 'Asia/Manila')]);
        $dupExpired = $this->actingAs($this->teacher)
            ->postJson("/api/teacher/quizzes/{$quizId}/duplicate")
            ->assertStatus(201);
        $this->assertNull($dupExpired->json('quiz.due_at'));
    }
}
