<?php

namespace Tests\Feature;

use App\Models\Assessment;
use App\Models\CalendarEvent;
use App\Models\Course;
use App\Models\Lesson;
use App\Models\LessonMaterial;
use App\Models\MatchingPair;
use App\Models\Question;
use App\Models\User;
use Database\Seeders\DefenseAcademicContentSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DefenseAcademicContentSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_creates_complete_idempotent_course_content(): void
    {
        Storage::fake('public');
        $courses = [
            ['DEF-IT411', 'Advanced Web Systems'],
            ['DEF-IT412', 'Applied Data Analytics'],
            ['DEF-IT413', 'Systems Analysis and Design'],
            ['DEF-IT414', 'Network Administration'],
        ];

        foreach ($courses as $index => [$code, $name]) {
            $instructor = User::factory()->create(['role' => 'instructor']);
            Course::create([
                'code' => $code,
                'name' => $name,
                'description' => 'Defense course',
                'instructor_id' => $instructor->id,
                'section' => 'BSIT 4'.chr(65 + $index),
                'year_level' => 'Fourth Year',
                'semester' => 'First Semester 2026-2027',
                'status' => 'active',
                'join_code' => 'TEST'.($index + 1).'CODE',
            ]);
        }

        $this->seed(DefenseAcademicContentSeeder::class);
        $this->seed(DefenseAcademicContentSeeder::class);

        $this->assertSame(12, Lesson::count());
        $this->assertSame(36, LessonMaterial::count());
        $this->assertSame(16, Assessment::count());
        $this->assertSame(64, Question::count());
        $this->assertSame(24, MatchingPair::count());
        $this->assertSame(16, CalendarEvent::count());
        $this->assertSame(5, Question::distinct()->count('type'));

        foreach (Course::whereIn('code', array_column($courses, 0))->get() as $course) {
            $this->assertSame(3, $course->lessons()->count());
            $this->assertSame(9, LessonMaterial::whereHas('lesson', fn ($query) => $query->where('course_id', $course->id))->count());
            $this->assertSame(4, $course->assessments()->count());
            $this->assertSame(1, $course->assessments()->where('type', 'individual_activity')->count());
        }

        foreach (LessonMaterial::all() as $material) {
            Storage::disk('public')->assertExists($material->file_path);
            $this->assertNotEmpty($material->extracted_text);
        }

        foreach (Assessment::where('type', 'individual_activity')->get() as $assessment) {
            Storage::disk('public')->assertExists($assessment->file_path);
        }
    }
}
