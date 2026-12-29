<?php

namespace Database\Seeders;

use App\Models\Assessment;
use App\Models\CalendarEvent;
use App\Models\Course;
use App\Models\Lesson;
use App\Models\LessonMaterial;
use App\Models\MatchingPair;
use App\Models\Question;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

class DefenseAcademicContentSeeder extends Seeder
{
    private const SPEC_PATH = 'seeders/data/defense_academic_content.json';

    private const ASSET_PATH = 'seeders/assets/defense-academic';

    public function run(): void
    {
        $spec = $this->specification();
        $counts = ['lessons' => 0, 'materials' => 0, 'assessments' => 0, 'questions' => 0];

        foreach ($spec['courses'] as $courseData) {
            $course = Course::where('code', $courseData['code'])->first();
            if (! $course) {
                throw new RuntimeException("Defense course {$courseData['code']} does not exist. Run DefenseAccountsSeeder first.");
            }

            DB::transaction(function () use ($course, $courseData, &$counts): void {
                $lessons = $this->seedLessons($course, $courseData, $counts);
                $this->seedAssessments($course, $courseData, $lessons, $counts);
            });
        }

        $this->command?->info(
            "Created or updated {$counts['lessons']} lessons, {$counts['materials']} PDF modules, "
            ."{$counts['assessments']} assessments, and {$counts['questions']} questions."
        );
    }

    private function specification(): array
    {
        $path = database_path(self::SPEC_PATH);
        $data = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        if (! is_array($data) || ($data['version'] ?? null) !== 1 || ! is_array($data['courses'] ?? null)) {
            throw new RuntimeException('The defense academic content specification is missing or invalid.');
        }

        return $data;
    }

    private function seedLessons(Course $course, array $courseData, array &$counts): array
    {
        $lessons = [];
        foreach ($courseData['lessons'] as $lessonIndex => $lessonData) {
            $order = $lessonIndex + 1;
            $lesson = Lesson::firstOrNew(['course_id' => $course->id, 'title' => $lessonData['title']]);
            $lesson->fill([
                'description' => $lessonData['description'],
                'topic' => $lessonData['topic'],
                'order' => $order,
                'is_published' => true,
            ]);
            if (! $lesson->exists) {
                $lesson->available_from = now()->subDay();
            }
            $lesson->save();
            $lessons[$order] = $lesson;
            $counts['lessons']++;

            foreach ($lessonData['modules'] as $moduleIndex => $moduleData) {
                $materialOrder = $moduleIndex + 1;
                $filename = sprintf(
                    'lesson-%02d-module-%02d-%s.pdf',
                    $order,
                    $materialOrder,
                    Str::slug($moduleData['title']),
                );
                $relativeAsset = Str::slug($course->code).DIRECTORY_SEPARATOR.$filename;
                $source = database_path(self::ASSET_PATH.DIRECTORY_SEPARATOR.$relativeAsset);
                if (! is_file($source)) {
                    throw new RuntimeException("Missing generated lesson PDF: {$relativeAsset}");
                }

                $storagePath = 'defense-academic/'.Str::slug($course->code).'/'.$filename;
                Storage::disk('public')->put($storagePath, (string) file_get_contents($source));
                LessonMaterial::updateOrCreate(
                    ['lesson_id' => $lesson->id, 'order' => $materialOrder],
                    [
                        'title' => 'Module '.$materialOrder.': '.$moduleData['title'],
                        'type' => 'pdf',
                        'file_path' => $storagePath,
                        'original_filename' => $filename,
                        'url' => null,
                        'extracted_text' => $this->moduleText($courseData, $lessonData, $moduleData),
                        'extraction_version' => 1,
                    ],
                );
                $counts['materials']++;
            }
        }

        return $lessons;
    }

    private function seedAssessments(Course $course, array $courseData, array $lessons, array &$counts): void
    {
        foreach ($courseData['assessments'] as $assessmentData) {
            $lesson = $lessons[(int) $assessmentData['lesson_order']];
            $assessment = Assessment::firstOrNew([
                'course_id' => $course->id,
                'title' => $assessmentData['title'],
            ]);
            $isNew = ! $assessment->exists;
            $isActivity = $assessmentData['type'] === 'individual_activity';
            $totalPoints = $isActivity
                ? (float) $assessmentData['total_points']
                : collect($assessmentData['questions'])->sum(fn (array $question) => (float) $question['points']);

            $assessment->fill([
                'lesson_id' => $lesson->id,
                'description' => $assessmentData['description'],
                'type' => $assessmentData['type'],
                'topic' => $assessmentData['topic'],
                'total_points' => $totalPoints,
                'time_limit_minutes' => $assessmentData['time_limit_minutes'],
                'max_attempts' => $assessmentData['max_attempts'],
                'is_published' => true,
                'score_visibility' => $isActivity ? 'instructor_release' : 'immediate',
                'assessment_stage' => 'regular',
                'passing_score' => $assessmentData['passing_score'],
                'allow_late_submissions' => false,
                'shuffle_questions' => ! $isActivity,
                'shuffle_choices' => ! $isActivity,
            ]);
            if ($isNew) {
                $assessment->available_from = now()->subDay();
                $assessment->due_date = now()->addDays((int) $assessmentData['due_days'])->endOfDay();
            }

            if ($isActivity) {
                [$filePath, $filename] = $this->storeActivityPdf($course, $assessmentData);
                $assessment->file_path = $filePath;
                $assessment->original_filename = $filename;
            } else {
                $assessment->file_path = null;
                $assessment->original_filename = null;
            }
            $assessment->save();
            $counts['assessments']++;

            foreach ($assessmentData['questions'] as $questionIndex => $questionData) {
                $question = Question::updateOrCreate(
                    ['assessment_id' => $assessment->id, 'order' => $questionIndex + 1],
                    [
                        'question_text' => $questionData['text'],
                        'type' => $questionData['type'],
                        'options' => $questionData['options'] ?? null,
                        'correct_answer' => $questionData['answer'] ?? null,
                        'points' => $questionData['points'],
                    ],
                );
                $counts['questions']++;

                foreach ($questionData['pairs'] ?? [] as $pairIndex => $pair) {
                    MatchingPair::updateOrCreate(
                        ['question_id' => $question->id, 'order' => $pairIndex + 1],
                        [
                            'left_item' => $pair['left'],
                            'right_item' => $pair['right'],
                            'correct_match' => $pair['right'],
                        ],
                    );
                }
            }

            $this->syncCalendarEvent($course, $assessment);
        }
    }

    private function storeActivityPdf(Course $course, array $assessmentData): array
    {
        $filename = 'activity-'.Str::slug($assessmentData['title']).'.pdf';
        $relativeAsset = Str::slug($course->code).DIRECTORY_SEPARATOR.$filename;
        $source = database_path(self::ASSET_PATH.DIRECTORY_SEPARATOR.$relativeAsset);
        if (! is_file($source)) {
            throw new RuntimeException("Missing generated activity PDF: {$relativeAsset}");
        }

        $storagePath = 'defense-academic/'.Str::slug($course->code).'/'.$filename;
        Storage::disk('public')->put($storagePath, (string) file_get_contents($source));

        return [$storagePath, $filename];
    }

    private function moduleText(array $course, array $lesson, array $module): string
    {
        $sections = [
            $course['title'],
            $lesson['title'],
            $module['title'],
            $module['summary'],
            "Learning objectives:\n- ".implode("\n- ", $module['objectives']),
            "Core concepts:\n- ".implode("\n- ", $module['concepts']),
            'Applied example: '.$module['example'],
            'Practice task: '.$module['practice'],
            'Key terms: '.implode(', ', $module['key_terms']),
            "Quick check:\n- ".implode("\n- ", $module['quick_check']),
        ];

        return implode("\n\n", $sections);
    }

    private function syncCalendarEvent(Course $course, Assessment $assessment): void
    {
        $eventType = match ($assessment->type) {
            'long_exam' => 'exam',
            'individual_activity' => 'activity',
            default => 'quiz',
        };
        $color = match ($eventType) {
            'exam' => '#918080',
            'activity' => '#7d9182',
            default => '#7c879a',
        };
        $date = Carbon::parse($assessment->due_date ?? $assessment->available_from);

        CalendarEvent::updateOrCreate(
            ['assessment_id' => $assessment->id],
            [
                'course_id' => $course->id,
                'user_id' => $course->instructor_id,
                'title' => 'Due: '.$assessment->title,
                'description' => $assessment->description,
                'event_type' => $eventType,
                'color' => $color,
                'start_date' => $date,
                'end_date' => null,
                'all_day' => false,
            ],
        );
    }
}
