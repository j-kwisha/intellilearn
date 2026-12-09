<?php

namespace Tests\Feature;

use App\Http\Controllers\AiController;
use App\Models\Assessment;
use App\Models\Course;
use App\Models\Submission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class AiRiskDeadlineTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_future_unsubmitted_assessments_are_not_missed_tasks(): void
    {
        Carbon::setTestNow('2026-12-09 12:00:00');
        [$student, $course, $assessments] = $this->riskDataset();

        $metrics = $this->metrics($student, $course, 4);

        $this->assertSame(0, $metrics['submission_count']);
        $this->assertSame(0.0, (float) $metrics['submission_rate']);
        $this->assertSame(0, $metrics['missed_tasks']);
        $this->assertSame(0, $metrics['quiz_submission_count']);
        $this->assertCount(4, $assessments);
    }

    public function test_early_submissions_count_without_penalizing_other_future_work(): void
    {
        Carbon::setTestNow('2026-12-09 12:00:00');
        [$student, $course, $assessments] = $this->riskDataset();
        $this->submission($student, $assessments[0], 82);
        $this->submission($student, $assessments[1], 78);

        $metrics = $this->metrics($student, $course, 4);

        $this->assertSame(2, $metrics['submission_count']);
        $this->assertSame(1, $metrics['quiz_submission_count']);
        $this->assertSame(1.0, (float) $metrics['submission_rate']);
        $this->assertSame(0, $metrics['missed_tasks']);
    }

    public function test_only_overdue_unsubmitted_assessments_reduce_the_rate_and_count_as_missed(): void
    {
        Carbon::setTestNow('2026-12-09 12:00:00');
        [$student, $course, $assessments] = $this->riskDataset();
        $this->submission($student, $assessments[0], 82);
        $this->submission($student, $assessments[1], 78);
        $assessments[2]->update(['due_date' => now()->subHour()]);

        $metrics = $this->metrics($student, $course, 4);

        $this->assertSame(2, $metrics['submission_count']);
        $this->assertSame(0.67, (float) $metrics['submission_rate']);
        $this->assertSame(1, $metrics['missed_tasks']);
    }

    private function riskDataset(): array
    {
        $instructor = User::factory()->create(['role' => 'instructor']);
        $student = User::factory()->create(['role' => 'student']);
        $course = Course::create([
            'name' => 'Deadline Risk Test',
            'code' => 'RISK-101',
            'instructor_id' => $instructor->id,
            'semester' => 'First Semester',
            'status' => 'active',
        ]);
        $types = ['quiz', 'long_exam', 'individual_activity', 'quiz'];
        $assessments = collect($types)->map(fn (string $type, int $index) => Assessment::create([
            'course_id' => $course->id,
            'title' => 'Assessment '.($index + 1),
            'type' => $type,
            'total_points' => 100,
            'max_attempts' => 1,
            'available_from' => now()->subDay(),
            'due_date' => now()->addDays($index + 1),
            'is_published' => true,
        ]));

        return [$student, $course, $assessments];
    }

    private function submission(User $student, Assessment $assessment, float $percentage): void
    {
        Submission::create([
            'user_id' => $student->id,
            'assessment_id' => $assessment->id,
            'attempt_number' => 1,
            'score' => $percentage,
            'total_points' => 100,
            'percentage' => $percentage,
            'status' => 'graded',
            'grading_status' => 'graded',
            'submitted_at' => now(),
            'graded_at' => now(),
        ]);
    }

    private function metrics(User $student, Course $course, int $totalAssessments): array
    {
        $method = new \ReflectionMethod(AiController::class, 'computeStudentMetrics');

        return $method->invoke(app(AiController::class), $student->id, $course->id, $totalAssessments);
    }
}
