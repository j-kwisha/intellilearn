<?php

namespace App\Http\Controllers;

use App\Models\LessonMaterial;
use App\Models\Submission;
use App\Services\MaterialContextService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

class AiController extends Controller
{
    private string $aiServiceUrl;

    public function __construct()
    {
        $this->aiServiceUrl = env('AI_SERVICE_URL', 'http://127.0.0.1:8001');
    }

    // ─────────────────────────────────────────────

    /**
     * POST /api/ai/recommend
     * Body: { quiz_avg, topic }
     */
    public function recommend(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'quiz_avg' => ['required', 'numeric', 'min:0', 'max:100'],
            'topic' => ['nullable', 'string', 'max:100'],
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
        $incorrectAnswers = $submission->answers->filter(fn ($a) => $a->is_correct === false);

        // Performance summary
        $summary = match (true) {
            $percentage >= 90 => 'Excellent work! You have a strong understanding of this topic.',
            $percentage >= 75 => 'Good job! You passed, but there is still room to improve.',
            $percentage >= 60 => 'You are close to passing. Review the topics below to improve.',
            default => 'You need to review this topic more carefully before the next attempt.',
        };

        // Weak areas from incorrect answers
        $weakTopics = $incorrectAnswers
            ->map(fn ($a) => $a->question?->topic ?? null)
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
            $suggestions[] = 'Focus on these topics: '.implode(', ', $weakTopics).'.';
        }
        if ($submission->assessment?->max_attempts > 1 && $percentage < 75) {
            $suggestions[] = 'You have remaining attempts — use them after reviewing.';
        }

        return response()->json([
            'score' => $submission->score,
            'total' => $submission->total_points,
            'percentage' => $percentage,
            'summary' => $summary,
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
            $contexts = app(MaterialContextService::class);
            $contexts->authorize($request->user(), $material);
            $context = $contexts->resolve($material);
            if (! $context['has_text']) {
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
        } catch (ConnectionException $error) {
            return response()->json(['response' => 'The assistant is taking too long to respond. Please try again shortly.', 'in_scope' => false], 503);
        }
        if ($response->failed()) {
            return response()->json(['response' => 'The assistant is currently unavailable. Please try again shortly.', 'in_scope' => false], 503);
        }
        $body = $response->json();
        if (! is_array($body) || ! is_string($body['response'] ?? null) || trim($body['response']) === '') {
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
        $contexts = app(MaterialContextService::class);
        $contexts->authorize($request->user(), $material);

        return response()->json($contexts->resolve($material));
    }

    // ─────────────────────────────────────────────
    // HELPER
    // ─────────────────────────────────────────────

}
