<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Grade;
use App\Models\LessonProgress;
use App\Models\Submission;
use App\Models\SubmissionAnswer;
use App\Models\User;
use Database\Seeders\DefenseAcademicContentSeeder;
use Database\Seeders\DefenseAccountsSeeder;
use Database\Seeders\DefenseStudentActivitySeeder;
use App\Services\ActivitySubmissionFileService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DefenseStudentActivitySeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_creates_idempotent_randomized_results_for_eighty_students(): void
    {
        Storage::fake('public');
        config(['app.key' => 'base64:'.base64_encode(str_repeat('d', 32))]);

        foreach (DefenseAccountsSeeder::COURSES as $courseIndex => [$code, $name, $section, $joinCode]) {
            $instructor = User::factory()->create(['role' => 'instructor']);
            $course = Course::create([
                'code' => $code,
                'name' => $name,
                'description' => 'Defense course',
                'instructor_id' => $instructor->id,
                'section' => $section,
                'year_level' => 'Fourth Year',
                'semester' => 'First Semester 2026-2027',
                'status' => 'active',
                'join_code' => $joinCode,
            ]);

            foreach (range(1, 40) as $studentIndex) {
                $student = User::factory()->create([
                    'role' => 'student',
                    'first_name' => 'Student'.($courseIndex + 1),
                    'last_name' => str_pad((string) $studentIndex, 2, '0', STR_PAD_LEFT),
                    'student_id' => sprintf('T%d-%03d', $courseIndex + 1, $studentIndex),
                ]);
                Enrollment::create(['course_id' => $course->id, 'user_id' => $student->id, 'status' => 'active']);
            }
        }

        $this->seed(DefenseAcademicContentSeeder::class);
        $this->seed(DefenseStudentActivitySeeder::class);
        $scoresBefore = Submission::orderBy('id')->pluck('percentage', 'id')->all();
        $this->seed(DefenseStudentActivitySeeder::class);

        $this->assertCount(320, $scoresBefore);
        $this->assertSame($scoresBefore, Submission::orderBy('id')->pluck('percentage', 'id')->all());
        $this->assertSame(320, Submission::count());
        $this->assertSame(1280, SubmissionAnswer::count());
        $this->assertSame(80, Grade::count());
        $this->assertSame(240, LessonProgress::count());
        $this->assertSame(56, Grade::where('remarks', 'Passed')->count());
        $this->assertSame(24, Grade::where('remarks', 'Failed')->count());

        foreach (Course::whereIn('code', array_column(DefenseAccountsSeeder::COURSES, 0))->get() as $course) {
            $this->assertSame(20, Grade::where('course_id', $course->id)->count());
            $this->assertSame(14, Grade::where('course_id', $course->id)->where('remarks', 'Passed')->count());
            $this->assertSame(6, Grade::where('course_id', $course->id)->where('remarks', 'Failed')->count());

            foreach ($course->assessments as $assessment) {
                $scores = Submission::where('assessment_id', $assessment->id)->pluck('percentage');
                $this->assertCount(20, $scores);
                $this->assertSame(14, $scores->filter(fn ($score) => (float) $score >= 75)->count());
                $this->assertSame(6, $scores->filter(fn ($score) => (float) $score < 75)->count());
                $this->assertGreaterThan(6, $scores->unique()->count());
            }
        }

        $activitySubmissions = Submission::whereHas('assessment', fn ($query) => $query->where('type', 'individual_activity'))->get();
        foreach ($activitySubmissions as $submission) {
            $this->assertNotNull($submission->file_path);
            Storage::disk('public')->assertExists($submission->file_path);
        }

        ob_start();
        app(ActivitySubmissionFileService::class)->stream($activitySubmissions->first()->file_path);
        $decryptedPdf = ob_get_clean();
        $this->assertStringStartsWith('%PDF-1.4', $decryptedPdf);
        $this->assertStringContainsString('COMPLETED INDIVIDUAL ACTIVITY', $decryptedPdf);
    }
}
