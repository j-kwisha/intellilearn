<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CourseSyllabusAndAssessmentLessonTest extends TestCase
{
    use RefreshDatabase;

    public function test_course_instructor_can_edit_syllabus_but_another_instructor_cannot(): void
    {
        $owner = User::factory()->create(['role' => 'instructor']);
        $other = User::factory()->create(['role' => 'instructor']);
        $course = $this->course($owner);

        $this->actingAs($owner)->putJson("/api/courses/{$course->id}", [
            'name' => 'Advanced Web Engineering',
            'code' => 'AWE-202',
            'description' => 'Course overview.',
            'syllabus_details' => "Learning outcomes\nAssessment policy",
            'consultation_hours' => 'Tuesday, 2:00-4:00 PM',
        ])->assertOk()
            ->assertJsonPath('course.name', 'Advanced Web Engineering')
            ->assertJsonPath('course.syllabus_details', "Learning outcomes\nAssessment policy");

        $this->assertDatabaseHas('courses', [
            'id' => $course->id,
            'code' => 'AWE-202',
            'consultation_hours' => 'Tuesday, 2:00-4:00 PM',
        ]);

        $this->actingAs($other)->putJson("/api/courses/{$course->id}", [
            'name' => 'Unauthorized edit',
        ])->assertForbidden();
    }

    public function test_assessment_creation_requires_a_lesson_from_the_same_course_and_returns_its_label(): void
    {
        $instructor = User::factory()->create(['role' => 'instructor']);
        $course = $this->course($instructor);
        $lesson = $course->lessons()->create(['title' => 'HTML Foundations', 'order' => 0, 'is_published' => true]);

        $payload = ['title' => 'Quiz 1', 'type' => 'quiz', 'max_attempts' => 1];
        $this->actingAs($instructor)->postJson("/api/courses/{$course->id}/assessments", $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('lesson_id');

        $created = $this->postJson("/api/courses/{$course->id}/assessments", $payload + ['lesson_id' => $lesson->id])
            ->assertCreated()->json('assessment');

        $this->getJson("/api/courses/{$course->id}/assessments")
            ->assertOk()
            ->assertJsonPath('assessments.0.id', $created['id'])
            ->assertJsonPath('assessments.0.lesson.title', 'HTML Foundations');
    }

    public function test_question_points_must_be_positive_whole_numbers(): void
    {
        $instructor = User::factory()->create(['role' => 'instructor']);
        $course = $this->course($instructor);
        $lesson = $course->lessons()->create(['title' => 'Integer Scores', 'order' => 0, 'is_published' => true]);
        $assessment = $course->assessments()->create([
            'lesson_id' => $lesson->id, 'title' => 'Whole Points', 'type' => 'quiz',
            'total_points' => 0, 'max_attempts' => 1,
        ]);

        $question = ['question_text' => 'What is two plus two?', 'type' => 'short_answer', 'correct_answer' => '4'];
        $this->actingAs($instructor)->postJson("/api/courses/{$course->id}/assessments/{$assessment->id}/questions", $question + ['points' => 2.5])
            ->assertUnprocessable()->assertJsonValidationErrors('points');

        $this->postJson("/api/courses/{$course->id}/assessments/{$assessment->id}/questions", $question + ['points' => 3])
            ->assertCreated()->assertJsonPath('question.points', '3.00');
    }

    private function course(User $instructor): Course
    {
        return Course::create([
            'name' => 'Web Engineering', 'code' => 'WEB-201',
            'semester' => 'First Semester', 'instructor_id' => $instructor->id,
        ]);
    }
}
