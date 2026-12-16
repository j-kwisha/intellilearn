<?php

namespace Tests\Feature;

use App\Models\Assessment;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Lesson;
use App\Models\LessonProgress;
use App\Models\LoginEvent;
use App\Models\Submission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class LearningAnalyticsTest extends TestCase
{
    use RefreshDatabase;

    public function test_student_and_instructor_receive_descriptive_course_analytics(): void
    {
        [$teacher, $student, $course, $first, $second] = $this->fixture();
        LessonProgress::create(['user_id' => $student->id, 'lesson_id' => $first->id, 'status' => 'done', 'completed_at' => now()]);
        $assessment = Assessment::create(['course_id' => $course->id, 'lesson_id' => $first->id, 'title' => 'Module check',
            'type' => 'quiz', 'is_published' => true, 'total_points' => 10]);
        Submission::create(['user_id' => $student->id, 'assessment_id' => $assessment->id, 'attempt_number' => 1,
            'status' => 'graded', 'score' => 8, 'total_points' => 10, 'percentage' => 80]);
        LoginEvent::create(['user_id' => $student->id, 'method' => 'password', 'logged_in_at' => now()]);

        Sanctum::actingAs($student);
        $this->getJson('/api/learning-analytics/student')->assertOk()
            ->assertJsonPath('courses.0.summary.progress_percent', 50)
            ->assertJsonPath('courses.0.summary.assessment_average', 80)
            ->assertJsonPath('courses.0.summary.login_count_14d', 1)
            ->assertJsonPath('courses.0.modules.0.status', 'done')
            ->assertJsonPath('courses.0.modules.1.status', 'pending');

        Sanctum::actingAs($teacher);
        $this->getJson("/api/learning-analytics/courses/{$course->id}")->assertOk()
            ->assertJsonPath('summary.total_students', 1)
            ->assertJsonPath('summary.average_module_completion', 50)
            ->assertJsonPath('summary.average_assessment_performance', 80)
            ->assertJsonPath('students.0.name', $student->full_name);
    }

    public function test_module_recommendations_are_validated_and_grounded_to_enrollment(): void
    {
        [, $student, $course, $first] = $this->fixture();
        Http::fake(['*/performance-recommendations' => Http::response([
            'summary' => 'Review the first module.', 'strengths' => [], 'weaknesses' => ['Foundations'],
            'recommendations' => [['title' => 'Review foundations', 'reason' => 'The module is incomplete.',
                'action' => 'Reopen the lesson and summarize one concept.', 'lesson_id' => $first->id]],
        ])]);
        Sanctum::actingAs($student);
        $this->getJson("/api/learning-analytics/courses/{$course->id}/recommendations?lesson_id={$first->id}")
            ->assertOk()->assertJsonPath('source', 'ai')->assertJsonPath('recommendations.0.lesson_id', $first->id);
        Http::assertSent(fn ($request) => $request->url() === 'http://127.0.0.1:8001/performance-recommendations'
            && $request['focus_lesson']['id'] === $first->id);

        $other = User::factory()->create(['role' => 'student']);
        Sanctum::actingAs($other);
        $this->getJson("/api/learning-analytics/courses/{$course->id}/recommendations")->assertForbidden();
    }

    private function fixture(): array
    {
        $teacher = User::factory()->create(['role' => 'instructor']);
        $student = User::factory()->create(['role' => 'student']);
        $course = Course::create(['name' => 'Web Systems', 'code' => 'WS'.fake()->unique()->numberBetween(100, 999),
            'semester' => '2026', 'instructor_id' => $teacher->id]);
        Enrollment::create(['user_id' => $student->id, 'course_id' => $course->id, 'status' => 'active']);
        $first = Lesson::create(['course_id' => $course->id, 'title' => 'Foundations', 'order' => 1, 'is_published' => true]);
        $second = Lesson::create(['course_id' => $course->id, 'title' => 'Application', 'order' => 2, 'is_published' => true]);

        return [$teacher, $student, $course, $first, $second];
    }
}
