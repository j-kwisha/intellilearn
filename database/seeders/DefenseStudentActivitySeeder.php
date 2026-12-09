<?php

namespace Database\Seeders;

use App\Models\Assessment;
use App\Models\Course;
use App\Models\LessonProgress;
use App\Models\Question;
use App\Models\Submission;
use App\Models\SubmissionAnswer;
use App\Models\User;
use App\Services\ActivitySubmissionFileService;
use App\Services\GradeCalculationService;
use Illuminate\Database\Seeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class DefenseStudentActivitySeeder extends Seeder
{
    private const STUDENTS_PER_COURSE = 20;

    private const PASSING_STUDENTS_PER_COURSE = 14;

    public function run(): void
    {
        $totals = ['students' => 0, 'submissions' => 0, 'answers' => 0, 'passed' => 0, 'failed' => 0];

        foreach (DefenseAccountsSeeder::COURSES as [$code]) {
            $course = Course::where('code', $code)->first();
            if (! $course) {
                throw new RuntimeException("Defense course {$code} does not exist. Run DefenseAccountsSeeder first.");
            }

            $students = User::query()
                ->where('role', 'student')
                ->whereHas('enrollments', fn ($query) => $query
                    ->where('course_id', $course->id)
                    ->where('status', 'active'))
                ->orderBy('last_name')
                ->orderBy('first_name')
                ->orderBy('id')
                ->limit(self::STUDENTS_PER_COURSE)
                ->get();

            if ($students->count() !== self::STUDENTS_PER_COURSE) {
                throw new RuntimeException("Defense course {$code} needs at least 20 active students.");
            }

            $assessments = $course->assessments()
                ->where('is_published', true)
                ->where('assessment_stage', 'regular')
                ->with(['questions.matchingPairs'])
                ->orderBy('id')
                ->get();

            if ($assessments->isEmpty()) {
                throw new RuntimeException("Defense course {$code} has no published assessments. Run DefenseAcademicContentSeeder first.");
            }

            DB::transaction(function () use ($course, $students, $assessments, &$totals): void {
                foreach ($students as $studentIndex => $student) {
                    $willPass = $studentIndex < self::PASSING_STUDENTS_PER_COURSE;
                    foreach ($assessments as $assessment) {
                        $percentage = $this->percentageFor($course, $assessment, $student, $willPass);
                        $this->submission($course, $assessment, $student, $percentage, $willPass, $totals);
                    }

                    $this->lessonProgress($course, $student, $studentIndex, $willPass);
                    app(GradeCalculationService::class)->recalculateStudent($course, $student->id);
                    $totals['students']++;
                    $totals[$willPass ? 'passed' : 'failed']++;
                }
            });
        }

        $this->command?->info(
            "Created or updated {$totals['submissions']} graded submissions and {$totals['answers']} answer records "
            ."for {$totals['students']} students ({$totals['passed']} passed, {$totals['failed']} failed)."
        );
    }

    private function submission(
        Course $course,
        Assessment $assessment,
        User $student,
        float $percentage,
        bool $willPass,
        array &$totals,
    ): void {
        $available = $assessment->available_from
            ? Carbon::parse($assessment->available_from)
            : now()->subDays(14);
        $submitted = $available->copy()->addDays(1 + $this->number("submitted|{$assessment->id}|{$student->id}", 0, 5))
            ->setTime(8 + $this->number("hour|{$assessment->id}|{$student->id}", 0, 8), $this->number("minute|{$assessment->id}|{$student->id}", 0, 59));
        if ($submitted->isFuture()) {
            $submitted = now()->subMinutes(10 + $this->number("recent|{$assessment->id}|{$student->id}", 0, 180));
        }

        $totalPoints = (float) $assessment->total_points;
        $score = round($totalPoints * $percentage / 100, 2);
        $submission = Submission::updateOrCreate(
            [
                'user_id' => $student->id,
                'assessment_id' => $assessment->id,
                'attempt_number' => 1,
            ],
            [
                'score' => $score,
                'total_points' => $totalPoints,
                'percentage' => $percentage,
                'status' => 'graded',
                'grading_status' => 'graded',
                'ai_feedback' => $willPass
                    ? 'Good work. The required concepts and evidence were demonstrated.'
                    : 'Review the lesson materials and strengthen the incomplete or incorrect parts before the next assessment.',
                'started_at' => $submitted->copy()->subMinutes(20 + $this->number("duration|{$assessment->id}|{$student->id}", 0, 35)),
                'submitted_at' => $submitted,
                'graded_at' => $submitted->copy()->addHours($assessment->type === 'individual_activity' ? 18 : 0),
                'question_order' => $assessment->questions->pluck('id')->values()->all(),
                'locked_at' => null,
                'lock_reason' => null,
            ],
        );

        if ($assessment->type === 'individual_activity') {
            $this->activityFile($course, $assessment, $student, $submission);
            SubmissionAnswer::where('submission_id', $submission->id)->delete();
        } else {
            $totals['answers'] += $this->answers($submission, $assessment->questions, $score);
        }

        $totals['submissions']++;
    }

    private function answers(Submission $submission, $questions, float $targetScore): int
    {
        $remaining = $targetScore;
        $ordered = $questions->values();
        if ($ordered->isNotEmpty()) {
            $offset = $this->number("question-order|{$submission->assessment_id}|{$submission->user_id}", 0, $ordered->count() - 1);
            $ordered = $ordered->slice($offset)->concat($ordered->slice(0, $offset))->values();
        }

        foreach ($ordered as $question) {
            $maximum = (float) $question->points;
            $earned = round(min($maximum, max(0, $remaining)), 2);
            $remaining = round(max(0, $remaining - $earned), 2);
            $correct = $earned >= $maximum;

            SubmissionAnswer::updateOrCreate(
                ['submission_id' => $submission->id, 'question_id' => $question->id],
                [
                    'answer_text' => $this->answerText($question, $earned),
                    'grading_status' => 'graded',
                    'grading_error_code' => null,
                    'is_correct' => $correct,
                    'points_earned' => $earned,
                    'ai_feedback' => $correct ? 'Correct.' : ($earned > 0 ? 'Partially correct.' : 'Review this concept.'),
                ],
            );
        }

        SubmissionAnswer::where('submission_id', $submission->id)
            ->whereNotIn('question_id', $questions->pluck('id'))
            ->delete();

        return $questions->count();
    }

    private function answerText(Question $question, float $earned): string
    {
        $maximum = (float) $question->points;
        $correct = $earned >= $maximum;

        if ($question->type === 'matching') {
            $pairs = $question->matchingPairs->values();
            $correctCount = $maximum > 0 ? (int) round($pairs->count() * $earned / $maximum) : 0;
            $answers = [];
            foreach ($pairs as $index => $pair) {
                $answers[$pair->id] = $index < $correctCount
                    ? $pair->correct_match
                    : 'No matching answer selected';
            }

            return json_encode($answers, JSON_UNESCAPED_UNICODE);
        }

        if ($question->type === 'enumeration') {
            $items = preg_split('/[\r\n;,]+/', (string) $question->correct_answer, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $correctCount = $maximum > 0 ? (int) round(count($items) * $earned / $maximum) : 0;

            return json_encode(array_slice(array_values($items), 0, $correctCount), JSON_UNESCAPED_UNICODE);
        }

        if ($correct) {
            return (string) $question->correct_answer;
        }

        if ($question->type === 'multiple_choice') {
            return (string) collect($question->options)->first(
                fn ($option) => mb_strtolower(trim((string) $option)) !== mb_strtolower(trim((string) $question->correct_answer)),
                'No answer',
            );
        }

        if ($question->type === 'true_false') {
            return mb_strtolower(trim((string) $question->correct_answer)) === 'true' ? 'False' : 'True';
        }

        return 'Needs further review';
    }

    private function activityFile(Course $course, Assessment $assessment, User $student, Submission $submission): void
    {
        if ($submission->file_path && Storage::disk('public')->exists($submission->file_path)) {
            return;
        }

        $filename = 'completed-'.strtolower(str_replace(' ', '-', $student->first_name.'-'.$student->last_name)).'.pdf';
        $temporary = tempnam(sys_get_temp_dir(), 'defense-activity-');
        if (! $temporary) {
            throw new RuntimeException('Could not prepare a sample activity submission.');
        }

        try {
            file_put_contents($temporary, $this->samplePdf([
                'INTELLILEARN - COMPLETED INDIVIDUAL ACTIVITY',
                'Student: '.$student->full_name,
                'Course: '.$course->code.' - '.$course->name,
                'Activity: '.$assessment->title,
                '',
                'The student reviewed the assigned scenario, documented the main findings,',
                'applied the course concepts, and provided a concise recommendation.',
                '',
                'This synthetic submission is included for title-defense demonstration data.',
            ]));
            $upload = new UploadedFile($temporary, $filename, 'application/pdf', null, true);
            $path = app(ActivitySubmissionFileService::class)->store($upload, $assessment->id, $student->id);
            $submission->update(['file_path' => $path, 'original_filename' => $filename]);
        } finally {
            @unlink($temporary);
        }
    }

    private function lessonProgress(Course $course, User $student, int $studentIndex, bool $willPass): void
    {
        foreach ($course->lessons()->orderBy('order')->get() as $lessonIndex => $lesson) {
            $done = $willPass ? $lessonIndex < 2 : $lessonIndex === 0;
            $status = $done ? 'done' : ($lessonIndex === 1 ? 'in_progress' : 'missing');
            $started = now()->subDays(18 - ($lessonIndex * 5))->subMinutes($studentIndex * 3);
            LessonProgress::updateOrCreate(
                ['user_id' => $student->id, 'lesson_id' => $lesson->id],
                [
                    'status' => $status,
                    'time_spent_seconds' => $done
                        ? 900 + $this->number("lesson-time|{$lesson->id}|{$student->id}", 0, 1500)
                        : ($status === 'in_progress' ? 180 + $this->number("lesson-start|{$lesson->id}|{$student->id}", 0, 420) : 0),
                    'started_at' => $status === 'missing' ? null : $started,
                    'completed_at' => $done ? $started->copy()->addMinutes(20) : null,
                ],
            );
        }
    }

    private function percentageFor(Course $course, Assessment $assessment, User $student, bool $willPass): float
    {
        $minimum = $willPass ? 78 : 42;
        $maximum = $willPass ? 98 : 68;
        $whole = $this->number("score|{$course->code}|{$assessment->id}|{$student->id}", $minimum, $maximum);
        $fraction = $this->number("score-fraction|{$course->code}|{$assessment->id}|{$student->id}", 0, 3) * 0.25;

        return min($maximum + 0.75, $whole + $fraction);
    }

    private function number(string $key, int $minimum, int $maximum): int
    {
        if ($maximum <= $minimum) {
            return $minimum;
        }

        return $minimum + (int) (hexdec(substr(hash('sha256', $key), 0, 8)) % ($maximum - $minimum + 1));
    }

    private function samplePdf(array $lines): string
    {
        $escape = fn (string $line) => str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $line);
        $commands = ['BT', '/F1 14 Tf', '54 760 Td'];
        foreach ($lines as $index => $line) {
            if ($index > 0) {
                $commands[] = '0 -25 Td';
            }
            $commands[] = '('.$escape($line).') Tj';
        }
        $commands[] = 'ET';
        $stream = implode("\n", $commands)."\n";
        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>',
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
            "<< /Length ".strlen($stream)." >>\nstream\n{$stream}endstream",
        ];
        $pdf = "%PDF-1.4\n";
        $offsets = [0];
        foreach ($objects as $index => $object) {
            $offsets[] = strlen($pdf);
            $pdf .= ($index + 1)." 0 obj\n{$object}\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= "xref\n0 ".(count($objects) + 1)."\n0000000000 65535 f \n";
        foreach (array_slice($offsets, 1) as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }

        return $pdf."trailer\n<< /Size ".(count($objects) + 1)." /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF\n";
    }
}
