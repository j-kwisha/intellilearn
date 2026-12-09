<?php

namespace App\Http\Controllers;

use App\Models\Assessment;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\LessonMaterial;
use App\Models\Submission;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

class AiController extends Controller
{
    private const MIN_ASSESSMENTS_FOR_RISK = 3;
    private const MIN_COMPLETED_ASSESSMENTS_FOR_RISK = 2;

    private string $aiServiceUrl;

    public function __construct()
    {
        $this->aiServiceUrl = env('AI_SERVICE_URL', 'http://127.0.0.1:8001');
    }

    // ─────────────────────────────────────────────
    // 1. AT-RISK PREDICTION (manual input)
    // ─────────────────────────────────────────────

    /**
     * POST /api/ai/predict
     * Manual input prediction (fallback form)
     */
    public function predict(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'quiz_avg'        => ['required', 'numeric', 'min:0', 'max:100'],
            'login_count'     => ['required', 'integer', 'min:0'],
            'submission_rate' => ['required', 'numeric', 'min:0', 'max:1'],
            'missed_tasks'    => ['required', 'integer', 'min:0'],
        ]);

        $response = Http::timeout(5)->post("{$this->aiServiceUrl}/predict", $validated);

        if ($response->failed()) {
            return response()->json(['message' => 'AI service is unavailable.'], 503);
        }

        return response()->json($response->json());
    }

    // ─────────────────────────────────────────────
    // 2. AT-RISK PREDICTION (auto — from DB metrics)
    // ─────────────────────────────────────────────

    /**
     * GET /api/ai/courses/{course}/student-risk
     * Instructor views risk for all students in a course (uses real DB data)
     */
    public function courseRisk(Request $request, Course $course): JsonResponse
    {
        $user = $request->user();
        $validated = $request->validate([
            'force_student_id' => ['nullable', 'integer', 'min:1'],
        ]);
        $forceStudentId = (int) ($validated['force_student_id'] ?? 0);

        if (! $user->isAdmin() && ! ($user->isInstructor() && $course->instructor_id === $user->id)) {
            return response()->json(['message' => 'Unauthorized.'], 403);
        }

        $students = $course->students()->wherePivot('status', 'active')
            ->select('users.id', 'first_name', 'last_name', 'email')
            ->get();

        $totalAssessments = Assessment::where('course_id', $course->id)
            ->where('is_published', true)
            ->where('type', '!=', 'paper_based')
            ->count();

        $results = [];

        foreach ($students as $student) {
            $metrics = $this->computeStudentMetrics($student->id, $course->id, $totalAssessments);
            $manualCalculation = $forceStudentId === $student->id;

            // Don't predict if student has no data yet
            if ($this->hasInsufficientData($metrics, $totalAssessments, $manualCalculation)) {
                $results[] = [
                    'student'          => $student,
                    'metrics'          => $metrics,
                    'at_risk'          => null,
                    'risk_probability' => null,
                    'status'           => 'not_assessed',
                    'reasons'          => [],
                    'assessment_count' => $totalAssessments,
                    'can_calculate_manually' => $metrics['quiz_submission_count'] >= 1,
                ];
                continue;
            }

            $aiResponse = Http::timeout(5)->post("{$this->aiServiceUrl}/predict", $this->predictionInput($metrics));

            $prediction = $aiResponse->successful()
                ? $aiResponse->json()
                : ['at_risk' => null, 'risk_probability' => null, 'safe_probability' => null, 'reasons' => []];

            $results[] = [
                'student'          => $student,
                'metrics'          => $metrics,
                'at_risk'          => $prediction['at_risk'],
                'risk_probability' => $prediction['risk_probability'],
                'status'           => 'assessed',
                'reasons'          => $prediction['reasons'] ?? [],
                'assessment_count' => $totalAssessments,
                'calculation_mode' => $manualCalculation ? 'manual' : 'automatic',
            ];
        }

        return response()->json(['results' => $results]);
    }

    /**
     * GET /api/ai/my-risk
     * Student views their own risk result (uses real DB data)
     */
    public function myRisk(Request $request): JsonResponse
    {
        $user = $request->user();
        $validated = $request->validate([
            'force_course_id' => ['nullable', 'integer', 'min:1'],
        ]);
        $forceCourseId = (int) ($validated['force_course_id'] ?? 0);

        if (! $user->isStudent()) {
            return response()->json(['message' => 'Only students can use this endpoint.'], 403);
        }

        // Get all active enrollments
        $enrollments = Enrollment::where('user_id', $user->id)
            ->where('status', 'active')
            ->with('course:id,name,code')
            ->get();

        $results = [];

        foreach ($enrollments as $enrollment) {
            $course = $enrollment->course;
            $totalAssessments = Assessment::where('course_id', $course->id)
                ->where('is_published', true)
                ->where('type', '!=', 'paper_based')
                ->count();

            $metrics = $this->computeStudentMetrics($user->id, $course->id, $totalAssessments);
            $manualCalculation = $forceCourseId === $course->id;

            // Don't predict if student has no data yet
            if ($this->hasInsufficientData($metrics, $totalAssessments, $manualCalculation)) {
                $results[] = [
                    'course'           => $course,
                    'metrics'          => $metrics,
                    'at_risk'          => null,
                    'risk_probability' => null,
                    'status'           => 'not_assessed',
                    'reasons'          => [],
                    'assessment_count' => $totalAssessments,
                    'can_calculate_manually' => $metrics['quiz_submission_count'] >= 1,
                ];
                continue;
            }

            $aiResponse = Http::timeout(5)->post("{$this->aiServiceUrl}/predict", $this->predictionInput($metrics));

            $prediction = $aiResponse->successful()
                ? $aiResponse->json()
                : ['at_risk' => null, 'risk_probability' => null, 'safe_probability' => null, 'reasons' => []];

            $results[] = [
                'course'           => $course,
                'metrics'          => $metrics,
                'at_risk'          => $prediction['at_risk'],
                'risk_probability' => $prediction['risk_probability'],
                'status'           => 'assessed',
                'reasons'          => $prediction['reasons'] ?? [],
                'assessment_count' => $totalAssessments,
                'calculation_mode' => $manualCalculation ? 'manual' : 'automatic',
            ];
        }

        return response()->json(['results' => $results]);
    }

    // ─────────────────────────────────────────────
    // 3. LEARNING RECOMMENDATIONS
    // ─────────────────────────────────────────────

    /**
     * POST /api/ai/recommend
     * Body: { quiz_avg, topic }
     */
    public function recommend(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'quiz_avg' => ['required', 'numeric', 'min:0', 'max:100'],
            'topic'    => ['nullable', 'string', 'max:100'],
        ]);

        $response = Http::timeout(5)->post("{$this->aiServiceUrl}/recommend", $validated);

        if ($response->failed()) {
            return response()->json(['message' => 'AI service is unavailable.'], 503);
        }

        return response()->json($response->json());
    }

    // ─────────────────────────────────────────────
    // 4. QUIZ FEEDBACK (rule-based, no AI call needed)
    // ─────────────────────────────────────────────

    /**
     * POST /api/ai/quiz-feedback
     * Body: { submission_id }
     * Generates instant feedback after quiz submission.
     */
    public function quizFeedback(Request $request): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'submission_id' => ['required', 'exists:submissions,id'],
        ]);

        $submission = Submission::where('id', $validated['submission_id'])
            ->where('user_id', $user->id)
            ->with(['answers.question', 'assessment'])
            ->first();

        if (! $submission) {
            return response()->json(['message' => 'Submission not found.'], 404);
        }

        $visibility = $submission->assessment?->score_visibility ?? 'immediate';
        if ($visibility === 'hidden' || ($visibility === 'instructor_release' && ! $submission->assessment?->scores_released_at)) {
            return response()->json(['message' => 'Scores and feedback are not available for this assessment.'], 403);
        }
        if ($submission->status !== 'graded' || in_array($submission->grading_status, ['pending', 'grading_error'], true)
            || $submission->percentage === null) {
            return response()->json(['message' => 'Feedback is available after grading is complete.'], 409);
        }

        $percentage = $submission->percentage ?? 0;
        $incorrectAnswers = $submission->answers->filter(fn($a) => $a->is_correct === false);

        // Performance summary
        $summary = match(true) {
            $percentage >= 90 => 'Excellent work! You have a strong understanding of this topic.',
            $percentage >= 75 => 'Good job! You passed, but there is still room to improve.',
            $percentage >= 60 => 'You are close to passing. Review the topics below to improve.',
            default           => 'You need to review this topic more carefully before the next attempt.',
        };

        // Weak areas from incorrect answers
        $weakTopics = $incorrectAnswers
            ->map(fn($a) => $a->question?->topic ?? null)
            ->filter()
            ->unique()
            ->values()
            ->toArray();

        // Suggestions
        $suggestions = [];
        if ($percentage < 75) {
            $suggestions[] = 'Review the lesson materials related to your incorrect answers.';
            $suggestions[] = 'Try re-reading the topics before your next attempt.';
        }
        if (count($weakTopics) > 0) {
            $suggestions[] = 'Focus on these topics: ' . implode(', ', $weakTopics) . '.';
        }
        if ($submission->assessment?->max_attempts > 1 && $percentage < 75) {
            $suggestions[] = 'You have remaining attempts — use them after reviewing.';
        }

        return response()->json([
            'score'       => $submission->score,
            'total'       => $submission->total_points,
            'percentage'  => $percentage,
            'summary'     => $summary,
            'weak_topics' => $weakTopics,
            'suggestions' => $suggestions,
        ]);
    }

    // ─────────────────────────────────────────────
    // 5. CHATBOT
    // ─────────────────────────────────────────────

    /** POST /api/ai/chatbot: material questions always use an authorized server-side source. */
    public function chatbot(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'message' => ['required', 'string', 'max:500'],
            'course_name' => ['nullable', 'string', 'max:255'],
            'material_id' => ['nullable', 'integer'],
            'history' => ['nullable', 'array', 'max:6'],
            'history.*.role' => ['required', 'in:user,assistant'],
            'history.*.content' => ['required', 'string', 'max:1000'],
            'lesson_context' => ['nullable', 'string', 'max:1000000'],
            'material_title' => ['nullable', 'string', 'max:255'],
        ]);
        $payload = array_intersect_key($validated, array_flip(['message', 'course_name', 'history']));
        $materialId = $validated['material_id'] ?? null;
        if ($materialId !== null) {
            $material = LessonMaterial::findOrFail($materialId);
            $contexts = app(\App\Services\MaterialContextService::class);
            $contexts->authorize($request->user(), $material);
            $context = $contexts->resolve($material);
            if (!$context['has_text']) {
                return response()->json(['response' => 'The module text is unavailable or could not be read. Please reopen the material or ask your instructor for a readable copy.',
                    'in_scope' => false, 'context_status' => $context['context_status']], 409);
            }
            $payload['lesson_context'] = $context['extracted_text'];
            $payload['material_title'] = $material->title;
            $conversation = $this->materialConversationResponse($validated['message'], $material->title);
            if ($conversation !== null) {
                return response()->json([
                    'response' => $conversation,
                    'in_scope' => true,
                    'sources' => [],
                    'context_scope' => 'conversation',
                ]);
            }
        } elseif ($request->filled('lesson_context') || $request->filled('material_title')) {
            return response()->json(['response' => 'Please reopen this material to load its current content.', 'in_scope' => false], 422);
        }
        try {
            $response = Http::timeout(25)->post("{$this->aiServiceUrl}/chatbot", $payload);
        } catch (\Illuminate\Http\Client\ConnectionException $error) {
            return response()->json(['response' => 'The assistant is taking too long to respond. Please try again shortly.', 'in_scope' => false], 503);
        }
        if ($response->failed()) {
            return response()->json(['response' => 'The assistant is currently unavailable. Please try again shortly.', 'in_scope' => false], 503);
        }
        $body = $response->json();
        if (!is_array($body) || !is_string($body['response'] ?? null) || trim($body['response']) === '') {
            return response()->json(['response' => 'The assistant could not return a readable answer. Please try again.', 'in_scope' => false], 502);
        }
        return response()->json($body);
    }

    private function materialConversationResponse(string $message, ?string $materialTitle = null): ?string
    {
        $normalized = mb_strtolower($message);
        $normalized = preg_replace('/[^\p{L}\p{N}\s]/u', ' ', $normalized) ?? '';
        $normalized = trim(preg_replace('/\s+/', ' ', $normalized) ?? '');
        $title = mb_substr(trim(preg_replace('/\s+/', ' ', (string) $materialTitle) ?? ''), 0, 120);
        $material = $title !== '' ? " “{$title}”" : ' this material';

        if (preg_match('/^(hi|hello|hey)( there)?$|^good (morning|afternoon|evening)$/', $normalized)) {
            return "Hello! I can help you study{$material}. Ask me to explain a topic, summarize the readable content, or find a specific term.";
        }
        if (preg_match('/^(thanks|thank you|thank you so much|thanks a lot)( that helps| for the help)?$/', $normalized)) {
            return "You're welcome! Ask another question whenever you want to continue studying{$material}.";
        }
        if (preg_match('/^(how are you|how are you doing)$/', $normalized)) {
            return "I'm ready to help you study{$material}. What would you like to understand?";
        }
        if (preg_match('/^(what|huh|what do you mean)$/', $normalized)) {
            return "I can answer questions about{$material}. You can ask for a summary, an explanation, or a specific topic from the readable content.";
        }
        if (preg_match('/^(no|nope|no thanks|no thank you)$/', $normalized)
            || preg_match('/^no (i m|im|i am) not (asking|telling) you\b/', $normalized)) {
            return "Understood. Tell me what you would like help with in{$material}.";
        }
        if (preg_match('/^(who are you|what are you|what is your name|what s your name)$/', $normalized)) {
            return "I'm IntelliLearn's material assistant. I use the readable text from{$material} to help explain and review its content.";
        }
        if (preg_match('/^(what can you do|can you help me|help|help me)( with (this|the) material)?$/', $normalized)) {
            return "I can explain, summarize, and locate topics in the readable text from{$material}. Try asking about a section heading or a specific concept.";
        }
        if (preg_match('/^(bye|goodbye|see you|see you later)$/', $normalized)) {
            return 'Goodbye! You can reopen this assistant whenever you want to continue studying.';
        }
        if (preg_match('/^(ok|okay|alright|got it|i understand|nice|great|cool)$/', $normalized)) {
            return "Great. Ask me another question whenever you want to continue with{$material}.";
        }

        return null;
    }

    /** GET /api/ai/materials/{material}/context: refresh legacy truncated text on first use. */
    public function materialContext(Request $request, LessonMaterial $material): JsonResponse
    {
        $contexts = app(\App\Services\MaterialContextService::class);
        $contexts->authorize($request->user(), $material);
        return response()->json($contexts->resolve($material));
    }

    // ─────────────────────────────────────────────
    // HELPER
    // ─────────────────────────────────────────────

    private function hasInsufficientData(array $metrics, int $totalAssessments, bool $manualCalculation = false): bool
    {
        // A manual check may use a smaller sample, but never fabricate a label
        // for a student who has not completed any assessment in this course.
        if ($manualCalculation) return ($metrics['quiz_submission_count'] ?? 0) < 1;

        // A risk label needs several assessment opportunities from this course;
        // one or two activities are too little evidence for a useful trend.
        if ($totalAssessments < self::MIN_ASSESSMENTS_FOR_RISK) return true;

        // Require results from at least two different assessments. Multiple
        // attempts on one assessment must not make a student eligible early.
        if (($metrics['submission_count'] ?? 0) < self::MIN_COMPLETED_ASSESSMENTS_FOR_RISK) return true;

        // The trained model uses quiz average, so at least one graded quiz is
        // required even if the student completed other activity types.
        if (($metrics['quiz_submission_count'] ?? 0) < 1) return true;

        // Student has made no submissions at all
        // Computed zero values may be represented as 0 or 0.0. Compare them
        // numerically so a brand-new student is never sent to the prediction
        // model merely because the value types differ.
        $hasNoSubmissions = (int) $metrics['login_count'] <= 0
            && (float) $metrics['submission_rate'] <= 0.0
            && (float) $metrics['quiz_avg'] <= 0.0;

        return $hasNoSubmissions;
    }

    private function computeStudentMetrics(int $studentId, int $courseId, int $totalAssessments): array
    {
        $now = now();
        $assessments = Assessment::query()
            ->where('course_id', $courseId)
            ->where('is_published', true)
            ->where('type', '!=', 'paper_based')
            ->get(['id', 'available_from', 'due_date']);

        // Quiz average from graded submissions
        $submissions = Submission::where('user_id', $studentId)
            ->where('status', 'graded')
            ->whereHas('assessment', fn($q) => $q->where('course_id', $courseId)->where('type', 'quiz'))
            ->get();

        $quizAvg = $submissions->count() > 0
            ? round($submissions->avg('percentage'), 2)
            : 0;
        $quizSubmissionCount = $submissions->pluck('assessment_id')->unique()->count();

        $submittedIds = Submission::where('user_id', $studentId)
            ->whereIn('assessment_id', $assessments->pluck('id'))
            ->whereIn('status', ['submitted', 'graded'])
            ->distinct()
            ->pluck('assessment_id');
        $submittedCount = $submittedIds->count();

        // Only assessments whose deadline has arrived can reduce the submission
        // rate. An early submission is also an eligible opportunity, but an
        // unfinished future assessment must not count against the student.
        $eligibleAssessments = $assessments->filter(function (Assessment $assessment) use ($submittedIds, $now): bool {
            if ($assessment->available_from && $assessment->available_from->gt($now)) return false;

            return $submittedIds->contains($assessment->id)
                || ! $assessment->due_date
                || $assessment->due_date->lte($now);
        });
        $eligibleIds = $eligibleAssessments->pluck('id');
        $eligibleSubmittedCount = $submittedIds->intersect($eligibleIds)->count();

        $submissionRate = $eligibleAssessments->isNotEmpty()
            ? round($eligibleSubmittedCount / $eligibleAssessments->count(), 2)
            : 0;

        // A task is missed only after its due date passes without a submission.
        $missedTasks = $assessments->filter(fn (Assessment $assessment) =>
            $assessment->due_date
            && $assessment->due_date->lt($now)
            && ! $submittedIds->contains($assessment->id)
        )->count();

        // Login count (approximate: number of distinct submission days as proxy)
        $loginCount = Submission::where('user_id', $studentId)
            ->whereHas('assessment', fn($q) => $q->where('course_id', $courseId))
            ->selectRaw('COUNT(DISTINCT DATE(created_at)) as days')
            ->value('days') ?? 0;

        return [
            'quiz_avg'        => $quizAvg,
            'login_count'     => (int) $loginCount,
            'submission_rate' => $submissionRate,
            'missed_tasks'    => $missedTasks,
            'submission_count' => $submittedCount,
            'quiz_submission_count' => $quizSubmissionCount,
        ];
    }

    private function predictionInput(array $metrics): array
    {
        return array_intersect_key($metrics, array_flip([
            'quiz_avg',
            'login_count',
            'submission_rate',
            'missed_tasks',
        ]));
    }
}
