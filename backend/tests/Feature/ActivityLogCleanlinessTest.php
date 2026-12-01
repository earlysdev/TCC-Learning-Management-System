<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ActivityLogCleanlinessTest extends TestCase
{
    use RefreshDatabase;

    private User $dean;
    private User $secretary;
    private User $teacher;
    private User $student;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dean = User::factory()->create([
            'name' => 'Christian Earl Sanolan',
            'role' => 'principal',
            'department' => 'CIT',
            'status' => 'active',
        ]);

        $this->secretary = User::factory()->create([
            'name' => 'Charlie Viador',
            'role' => 'secretary',
            'department' => 'CIT',
            'status' => 'active',
        ]);

        $this->teacher = User::factory()->create([
            'name' => 'Faculty Teacher',
            'role' => 'teacher',
            'department' => 'CIT',
            'grade' => '1st Year',
            'status' => 'active',
        ]);

        $this->student = User::factory()->create([
            'name' => 'Sample Student',
            'role' => 'student',
            'department' => 'CIT',
            'grade' => '1st Year',
            'section' => 'Block - 1A',
            'status' => 'active',
        ]);
    }

    public function test_api_connection_and_settings_reads_are_not_recorded_in_activity_logs(): void
    {
        $this->actingAs($this->dean)->getJson('/api/system-settings')->assertStatus(200);
        $this->actingAs($this->dean)->getJson('/api/dean/security-logs')->assertStatus(200);
        $this->actingAs($this->secretary)->getJson('/api/activity-logs')->assertStatus(200);
        $this->actingAs($this->teacher)->getJson('/api/teacher/dashboard')->assertStatus(200);

        $this->assertEquals(0, ActivityLog::where('action', 'like', 'GET %')->count());
        $this->assertEquals(0, ActivityLog::where('action', 'like', '%system-settings%')->count());
    }

    public function test_secretary_and_dean_receive_clean_titles_and_descriptions_without_api_config_exposure(): void
    {
        // Trigger real user interactions
        $this->actingAs($this->teacher)->postJson('/api/teacher/quizzes', [
            'title' => 'Clean Logging Quiz',
            'subject' => 'IT 101 • Computing',
            'topic' => 'Hardware Fundamentals',
            'due_at' => now()->addDays(2)->toIso8601String(),
            'questions' => [
                [
                    'type' => 'true_false',
                    'prompt' => 'CPU executes program instructions.',
                    'options' => ['True', 'False'],
                    'correct_index' => 0,
                ],
            ],
        ])->assertStatus(201);

        $this->actingAs($this->dean)->postJson('/api/announcements', [
            'title' => 'Exam Schedule Notice',
            'content' => 'Midterm exams begin next Monday.',
            'target_role' => 'student',
        ])->assertStatus(201);

        // Simulate legacy raw API logs stored in the database before cleanup
        ActivityLog::create([
            'user_id' => $this->dean->id,
            'action' => 'GET api/system-settings',
            'description' => 'Executed GET on api/system-settings',
        ]);
        ActivityLog::create([
            'user_id' => $this->secretary->id,
            'action' => 'POST api/users',
            'description' => 'Executed POST on api/users',
        ]);

        // Both Secretary and Dean receive clean user-facing Titles & Descriptions
        foreach ([$this->secretary, $this->dean] as $viewer) {
            $res = $this->actingAs($viewer)->getJson('/api/activity-logs')->assertStatus(200);
            $logs = $res->json('data.data');

            $this->assertNotEmpty($logs);

            foreach ($logs as $row) {
                $title = (string) ($row['title'] ?? '');
                $desc = (string) ($row['description'] ?? '');
                $this->assertNotEmpty($title);
                $this->assertNotEmpty($desc);

                // Must never leak raw API endpoints or system-settings noise
                $this->assertStringNotContainsString('api/system-settings', strtolower($title . ' ' . $desc));
                $this->assertStringNotContainsString('executed get on', strtolower($desc));
                $this->assertStringNotContainsString('executed post on', strtolower($desc));
            }

            $titles = array_column($logs, 'title');
            $this->assertContains('Quiz Created', $titles);
            $this->assertContains('Announcement Posted', $titles);
            $this->assertContains('User Account Created', $titles);
        }

        // Student cannot access admin activity logs
        $this->actingAs($this->student)->getJson('/api/activity-logs')->assertStatus(403);

        // Search by clean title ("Quiz Created") and actor name ("Christian") works cleanly on server
        $searchTitleRes = $this->actingAs($this->secretary)
            ->getJson('/api/activity-logs?search=' . urlencode('Quiz Created'))
            ->assertStatus(200);
        $this->assertNotEmpty($searchTitleRes->json('data.data'));
        $this->assertContains('Quiz Created', array_column($searchTitleRes->json('data.data'), 'title'));

        $searchActorRes = $this->actingAs($this->secretary)
            ->getJson('/api/activity-logs?search=' . urlencode('Christian'))
            ->assertStatus(200);
        $this->assertNotEmpty($searchActorRes->json('data.data'));
    }
}
