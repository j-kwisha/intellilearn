<?php

declare(strict_types=1);

use App\Models\Assessment;
use App\Models\Course;
use App\Models\Grade;
use App\Models\Submission;
use Illuminate\Contracts\Console\Kernel;

require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$courseCodes = ['DEF-IT411', 'DEF-IT412', 'DEF-IT413', 'DEF-IT414'];
$rows = [];
$recordNumber = 0;

$courses = Course::query()
    ->whereIn('code', $courseCodes)
    ->orderBy('code')
    ->get();

foreach ($courses as $course) {
    $totalAssessments = Assessment::query()
        ->where('course_id', $course->id)
        ->where('is_published', true)
        ->count();

    $grades = Grade::query()
        ->where('course_id', $course->id)
        ->whereNotNull('overall_grade')
        ->whereHas('user.enrollments', fn ($query) => $query
            ->where('course_id', $course->id)
            ->where('status', 'active'))
        ->with('user:id')
        ->orderBy('user_id')
        ->get();

    foreach ($grades as $grade) {
        $studentId = (int) $grade->user_id;
        $quizSubmissions = Submission::query()
            ->where('user_id', $studentId)
            ->where('status', 'graded')
            ->whereHas('assessment', fn ($query) => $query
                ->where('course_id', $course->id)
                ->where('type', 'quiz'))
            ->get();

        $submittedCount = Submission::query()
            ->where('user_id', $studentId)
            ->whereHas('assessment', fn ($query) => $query->where('course_id', $course->id))
            ->whereIn('status', ['submitted', 'graded'])
            ->distinct()
            ->count('assessment_id');

        $loginCount = (int) (Submission::query()
            ->where('user_id', $studentId)
            ->whereHas('assessment', fn ($query) => $query->where('course_id', $course->id))
            ->selectRaw('COUNT(DISTINCT DATE(created_at)) as days')
            ->value('days') ?? 0);

        $recordNumber++;
        $rows[] = [
            'record_id' => sprintf('EXP-%03d', $recordNumber),
            'course_code' => $course->code,
            'quiz_avg' => $quizSubmissions->isEmpty()
                ? 0.0
                : round((float) $quizSubmissions->avg('percentage'), 2),
            'login_count' => $loginCount,
            'submission_rate' => $totalAssessments > 0
                ? round($submittedCount / $totalAssessments, 2)
                : 0.0,
            'missed_tasks' => max(0, $totalAssessments - $submittedCount),
            'outcome_grade' => round((float) $grade->overall_grade, 2),
            'outcome_remarks' => (string) $grade->remarks,
            'at_risk' => strcasecmp((string) $grade->remarks, 'Failed') === 0 ? 1 : 0,
        ];
    }
}

$payload = [
    'generated_at' => now()->toIso8601String(),
    'source' => 'IntelliLearn production database synthetic title-defense records',
    'label_definition' => 'at_risk = 1 when final course remarks are Failed (overall grade below 75); otherwise 0',
    'feature_definition' => 'Features reproduce AiController::computeStudentMetrics for each course.',
    'rows' => $rows,
];

echo 'INTELLILEARN_DATASET_BASE64='.base64_encode(json_encode($payload, JSON_THROW_ON_ERROR)).PHP_EOL;
