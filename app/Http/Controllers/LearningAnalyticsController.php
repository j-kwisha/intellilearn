<?php

namespace App\Http\Controllers;

use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Lesson;
use App\Models\LoginEvent;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;

class LearningAnalyticsController extends Controller
{
    public function studentOverview(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user->isStudent()) {
            return response()->json(['message' => 'Students only.'], 403);
        }

        $courses = Enrollment::query()
            ->where('user_id', $user->id)
            ->where('status', 'active')
            ->with('course:id,name,code')
            ->get()
            ->pluck('course')
            ->filter()
            ->map(fn (Course $course) => $this->studentCourseAnalytics($user, $course))
            ->values();

        return response()->json(['courses' => $courses]);
    }

    public function courseOverview(Request $request, Course $course): JsonResponse
    {
        $user = $request->user();
        if (! $user->isAdmin() && ! ($user->isInstructor() && $course->instructor_id === $user->id)) {
            return response()->json(['message' => 'Unauthorized.'], 403);
        }

        $students = $course->students()
            ->wherePivot('status', 'active')
            ->select('users.id', 'users.first_name', 'users.last_name', 'users.email', 'users.last_login_at')
            ->get();
        $studentAnalytics = $students
            ->map(fn (User $student) => $this->studentCourseAnalytics($student, $course))
            ->values();

        $lessons = $this->publishedLessons($course);
        $modules = $lessons->map(function (Lesson $lesson, int $index) use ($studentAnalytics) {
            $rows = $studentAnalytics->map(fn (array $analytics) => collect($analytics['modules'])->firstWhere('id', $lesson->id))->filter();
            $scores = $rows->pluck('assessment_average')->filter(fn ($score) => $score !== null);
            $completed = $rows->where('status', 'done')->count();

            return [
                'id' => $lesson->id,
                'label' => 'Module '.($index + 1),
                'title' => $lesson->title,
                'class_completion_percent' => $rows->count() ? round(($completed / $rows->count()) * 100, 1) : 0,
                'class_assessment_average' => $scores->isNotEmpty() ? round($scores->avg(), 1) : null,
                'assessment_count' => (int) ($rows->first()['assessment_count'] ?? 0),
            ];
        })->values();

        $studentRows = $students->map(function (User $student) use ($studentAnalytics) {
            $analytics = $studentAnalytics->firstWhere('student.id', $student->id);

            return [
                'id' => $student->id,
                'name' => trim($student->first_name.' '.$student->last_name),
                'email' => $student->email,
                ...$analytics['summary'],
            ];
        })->values();
        $performance = $studentRows->pluck('assessment_average')->filter(fn ($score) => $score !== null);

        return response()->json([
            'course' => $course->only(['id', 'name', 'code']),
            'summary' => [
                'total_students' => $students->count(),
                'average_module_completion' => $studentRows->isNotEmpty() ? round($studentRows->avg('progress_percent'), 1) : 0,
                'average_assessment_performance' => $performance->isNotEmpty() ? round($performance->avg(), 1) : null,
                'active_students_14d' => $studentRows->where('login_count_14d', '>', 0)->count(),
            ],
            'trend' => $modules->map(fn (array $module) => [
                'label' => $module['label'],
                'title' => $module['title'],
                'completion' => $module['class_completion_percent'],
                'assessment' => $module['class_assessment_average'],
            ])->values(),
            'modules' => $modules,
            'students' => $studentRows,
        ]);
    }

    public function recommendations(Request $request, Course $course): JsonResponse
    {
        $user = $request->user();
        if (! $user->isStudent() || ! Enrollment::where('user_id', $user->id)->where('course_id', $course->id)->where('status', 'active')->exists()) {
            return response()->json(['message' => 'You are not actively enrolled in this course.'], 403);
        }

        $validated = $request->validate(['lesson_id' => ['nullable', 'integer', 'exists:lessons,id']]);
        $focusLesson = isset($validated['lesson_id']) ? Lesson::where('course_id', $course->id)->findOrFail($validated['lesson_id']) : null;
        $analytics = $this->studentCourseAnalytics($user, $course);
        $fallback = $this->fallbackRecommendations($analytics, $focusLesson);

        $lessons = $this->publishedLessons($course);
        $materialExcerpt = $lessons
            ->when($focusLesson, fn (Collection $items) => $items->where('id', $focusLesson->id))
            ->flatMap(fn (Lesson $lesson) => $lesson->materials)
            ->pluck('extracted_text')
            ->filter()
            ->implode("\n\n");
        $payload = [
            'course' => $analytics['course'],
            'summary' => $analytics['summary'],
            'modules' => $analytics['modules'],
            'focus_lesson' => $focusLesson?->only(['id', 'title', 'description', 'topic']),
            'material_excerpt' => mb_substr($materialExcerpt, 0, 12000),
        ];

        try {
            $response = Http::timeout(25)->post(rtrim(env('AI_SERVICE_URL', 'http://127.0.0.1:8001'), '/').'/performance-recommendations', $payload);
            $body = $response->successful() ? $response->json() : null;
            if ($this->validRecommendationResponse($body)) {
                return response()->json([...$body, 'source' => 'ai', 'generated_at' => now()->toIso8601String()]);
            }
        } catch (\Throwable) {
            // The deterministic plan keeps learning analytics useful during provider outages.
        }

        return response()->json([...$fallback, 'source' => 'data_fallback', 'generated_at' => now()->toIso8601String()]);
    }

    private function studentCourseAnalytics(User $student, Course $course): array
    {
        $lessons = $this->publishedLessons($course);
        $progress = $lessons->flatMap->progress->where('user_id', $student->id)->keyBy('lesson_id');
        $assessments = $lessons->flatMap->assessments->where('is_published', true);
        $submissions = $assessments->flatMap->submissions
            ->where('user_id', $student->id)
            ->where('status', 'graded')
            ->filter(fn ($submission) => $submission->percentage !== null)
            ->groupBy('assessment_id')
            ->map(fn (Collection $attempts) => $attempts->sortByDesc(fn ($attempt) => (float) $attempt->percentage)->first());

        $modules = $lessons->map(function (Lesson $lesson, int $index) use ($progress, $assessments, $submissions) {
            $record = $progress->get($lesson->id);
            $moduleAssessments = $assessments->where('lesson_id', $lesson->id);
            $moduleScores = $moduleAssessments->pluck('id')->map(fn ($id) => $submissions->get($id)?->percentage)->filter(fn ($score) => $score !== null)->map(fn ($score) => (float) $score);
            $status = $record?->status ?? 'pending';

            return [
                'id' => $lesson->id,
                'label' => 'Module '.($index + 1),
                'title' => $lesson->title,
                'topic' => $lesson->topic,
                'status' => $status,
                'completion_percent' => match ($status) {
                    'done' => 100, 'in_progress' => 50, default => 0
                },
                'time_spent_seconds' => (int) ($record?->time_spent_seconds ?? 0),
                'assessment_count' => $moduleAssessments->count(),
                'assessments_completed' => $moduleScores->count(),
                'assessment_average' => $moduleScores->isNotEmpty() ? round($moduleScores->avg(), 1) : null,
            ];
        })->values();

        $scores = $submissions->pluck('percentage')->map(fn ($score) => (float) $score);
        $loginEvents = LoginEvent::query()->where('user_id', $student->id)->where('logged_in_at', '>=', now()->subDays(13)->startOfDay())->get();
        $loginSeries = collect(range(13, 0))->map(function (int $daysAgo) use ($loginEvents, $student) {
            $date = now()->subDays($daysAgo);
            $count = $loginEvents->filter(fn (LoginEvent $event) => $event->logged_in_at->isSameDay($date))->count();
            if ($loginEvents->isEmpty() && $student->last_login_at?->isSameDay($date)) {
                $count = 1;
            }

            return ['date' => $date->toDateString(), 'label' => $date->format('M j'), 'count' => $count];
        });
        $lastLogin = $loginEvents->max('logged_in_at') ?: $student->last_login_at;

        return [
            'student' => ['id' => $student->id, 'name' => trim($student->first_name.' '.$student->last_name)],
            'course' => $course->only(['id', 'name', 'code']),
            'summary' => [
                'modules_done' => $modules->where('status', 'done')->count(),
                'modules_total' => $modules->count(),
                'progress_percent' => $modules->isNotEmpty() ? round(($modules->where('status', 'done')->count() / $modules->count()) * 100, 1) : 0,
                'assessment_average' => $scores->isNotEmpty() ? round($scores->avg(), 1) : null,
                'assessments_completed' => $submissions->count(),
                'assessments_total' => $assessments->count(),
                'login_count_14d' => $loginSeries->sum('count'),
                'last_login_at' => $lastLogin?->toIso8601String(),
            ],
            'trend' => $modules->map(fn (array $module) => [
                'label' => $module['label'],
                'title' => $module['title'],
                'completion' => $module['completion_percent'],
                'assessment' => $module['assessment_average'],
            ])->values(),
            'login_activity' => $loginSeries->values(),
            'modules' => $modules,
        ];
    }

    private function publishedLessons(Course $course): Collection
    {
        return Lesson::query()
            ->where('course_id', $course->id)
            ->where('is_published', true)
            ->with(['progress', 'materials', 'assessments' => fn ($query) => $query->where('is_published', true)->with('submissions')])
            ->orderBy('order')->orderBy('id')->get();
    }

    private function fallbackRecommendations(array $analytics, ?Lesson $focusLesson): array
    {
        $modules = collect($analytics['modules']);
        $focus = $focusLesson ? $modules->firstWhere('id', $focusLesson->id) : null;
        $weak = $modules->filter(fn ($module) => $module['assessment_average'] !== null && $module['assessment_average'] < 75)->sortBy('assessment_average');
        $pending = $modules->where('status', '!=', 'done');
        $strengths = $modules->filter(fn ($module) => $module['status'] === 'done' && ($module['assessment_average'] === null || $module['assessment_average'] >= 75))->pluck('title')->take(3)->values()->all();
        $recommendations = [];

        if ($focus) {
            $recommendations[] = [
                'title' => 'Review '.$focus['title'],
                'reason' => $focus['assessment_average'] !== null ? "Your current module assessment average is {$focus['assessment_average']}%." : 'This module has no graded assessment result yet.',
                'action' => 'Reopen the module materials, ask the module assistant about one unclear concept, then complete or retry its assessment.',
                'lesson_id' => $focus['id'],
            ];
        }
        foreach ($weak->take(2) as $module) {
            $recommendations[] = [
                'title' => 'Strengthen '.$module['title'],
                'reason' => "This is a lower-performing module at {$module['assessment_average']}%.",
                'action' => 'Review the examples in this module and write a short explanation of the hardest concept before your next attempt.',
                'lesson_id' => $module['id'],
            ];
        }
        if (count($recommendations) < 3 && $pending->isNotEmpty()) {
            $module = $pending->first();
            $recommendations[] = [
                'title' => 'Continue '.$module['title'],
                'reason' => 'This module is not marked complete yet.',
                'action' => 'Finish the remaining material, mark the module done, and complete its linked assessment.',
                'lesson_id' => $module['id'],
            ];
        }
        if (count($recommendations) === 0) {
            $recommendations[] = [
                'title' => 'Maintain your progress',
                'reason' => 'Your completed modules and recorded assessment results are currently on track.',
                'action' => 'Review one completed module this week and continue to the next available module.',
                'lesson_id' => $modules->first()['id'] ?? null,
            ];
        }

        return [
            'summary' => $focus ? 'This plan focuses on your latest module using your recorded completion and assessment data.' : 'This plan uses your module completion and assessment results for this course.',
            'strengths' => $strengths,
            'weaknesses' => $weak->pluck('title')->take(3)->values()->all(),
            'recommendations' => array_slice($recommendations, 0, 3),
        ];
    }

    private function validRecommendationResponse(mixed $body): bool
    {
        if (! is_array($body) || ! is_string($body['summary'] ?? null) || ! is_array($body['recommendations'] ?? null)) {
            return false;
        }
        if (count($body['recommendations']) < 1 || count($body['recommendations']) > 3) {
            return false;
        }

        return collect($body['recommendations'])->every(fn ($item) => is_array($item)
            && is_string($item['title'] ?? null)
            && is_string($item['reason'] ?? null)
            && is_string($item['action'] ?? null));
    }
}
