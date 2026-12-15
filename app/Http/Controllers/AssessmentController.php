<?php

namespace App\Http\Controllers;

use App\Models\Assessment;
use App\Models\CalendarEvent;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Question;
use App\Models\Rubric;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use App\Services\RubricService;
use App\Services\EssayReferenceService;
use App\Services\DocumentTextService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class AssessmentController extends Controller
{
    /**
     * LIST ALL ASSESSMENTS FOR A COURSE
     *
     * GET /api/courses/{course}/assessments
     * Optional query params: ?type=quiz (filter by type)
     *
     * Students see published only. Instructors/admins see all.
     */
    public function index(Request $request, Course $course): JsonResponse
    {
        $user = $request->user();

        if (! $this->canAccessCourse($user, $course)) {
            return response()->json(['message' => 'You do not have access to this course.'], 403);
        }

        $query = $course->assessments()->with('lesson:id,title,order')->withCount('questions');

        // Students only see published assessments
        if ($user->isStudent()) {
            $query->where('is_published', true);
        }

        // Optional filter by type
        if ($request->has('type')) {
            $query->where('type', $request->type);
        }

        $assessments = $query->orderBy('created_at', 'desc')->get();

        // For students, attach their submission count and best score
        if ($user->isStudent()) {
            $assessments->each(function ($assessment) use ($user) {
                $submissions = $assessment->submissions()
                    ->where('user_id', $user->id)
                    ->get();

                $visibility = $assessment->score_visibility ?? 'immediate';
                $scoresVisible = $visibility === 'immediate' ||
                    ($visibility === 'instructor_release' && $assessment->scores_released_at !== null);

                $assessment->my_attempts   = $submissions->count();
                $assessment->my_grading_status = $submissions->sortByDesc('id')->first()?->grading_status;
                $assessment->my_best_score = $scoresVisible ? $submissions->max('percentage') : null;
                $assessment->can_retake    = $submissions->count() < $assessment->max_attempts;
            });
        }

        return response()->json(['assessments' => $assessments]);
    }

    public function testBankSources(Request $request, Course $course): JsonResponse
    {
        if (!$this->canManageCourse($request->user(), $course)) return response()->json(['message' => 'You do not have access to this course.'], 403);
        $eligibleTypes = ['multiple_choice', 'true_false', 'short_answer', 'matching', 'enumeration'];
        $sources = $course->assessments()->withCount(['questions as eligible_question_count' => fn ($query) => $query->whereIn('type', $eligibleTypes)])
            ->orderByDesc('created_at')->get(['id', 'title', 'is_published']);
        return response()->json(['assessments' => $sources]);
    }

    public function importQuestionBank(Request $request, Course $course, Assessment $assessment): JsonResponse
    {
        if (!$this->canManageCourse($request->user(), $course) || $assessment->course_id !== $course->id) {
            return response()->json(['message' => 'You cannot use the question bank for this assessment.'], 403);
        }
        if ($assessment->is_published || $assessment->submissions()->exists()) {
            return response()->json(['message' => 'Questions can only be added from the bank before students begin this assessment.'], 422);
        }
        $data = $request->validate([
            'sources' => ['required', 'array', 'min:1', 'max:10'],
            'sources.*.assessment_id' => ['required', 'integer', 'distinct', 'exists:assessments,id'],
            'sources.*.count' => ['required', 'integer', 'min:1', 'max:50'],
        ]);
        $eligibleTypes = ['multiple_choice', 'true_false', 'short_answer', 'matching', 'enumeration'];
        $selected = [];
        foreach ($data['sources'] as $source) {
            $sourceAssessment = Assessment::whereKey($source['assessment_id'])->where('course_id', $course->id)->first();
            if (!$sourceAssessment || $sourceAssessment->id === $assessment->id) {
                throw ValidationException::withMessages(['sources' => 'Choose other assessments from this same course.']);
            }
            $questions = Question::where('assessment_id', $sourceAssessment->id)->whereIn('type', $eligibleTypes)->with('matchingPairs')->inRandomOrder()->limit($source['count'])->get();
            if ($questions->count() !== (int) $source['count']) {
                throw ValidationException::withMessages(['sources' => "{$sourceAssessment->title} does not have enough reusable objective questions."]);
            }
            $selected[] = $questions;
        }
        $created = DB::transaction(function () use ($assessment, $selected) {
            $order = $assessment->questions()->max('order') ?? -1;
            $result = [];
            foreach ($selected as $sourceQuestions) foreach ($sourceQuestions as $sourceQuestion) {
                $question = $assessment->questions()->create([
                    'question_text' => $sourceQuestion->question_text, 'type' => $sourceQuestion->type,
                    'options' => $sourceQuestion->options, 'correct_answer' => $sourceQuestion->correct_answer,
                    'points' => $sourceQuestion->points, 'order' => ++$order,
                ]);
                if ($sourceQuestion->type === 'matching') {
                    foreach ($sourceQuestion->matchingPairs as $pair) {
                        $question->matchingPairs()->create([
                            'left_item' => $pair->left_item, 'right_item' => $pair->right_item,
                            'correct_match' => $pair->correct_match, 'order' => $pair->order,
                        ]);
                    }
                }
                $result[] = $question;
            }
            $assessment->update(['total_points' => $assessment->questions()->sum('points')]);
            return $result;
        });
        \App\Models\ActivityLog::record($request->user(), 'assessment.questions_imported', $course, 'assessment', $assessment->id, [
            'title' => $assessment->title, 'question_count' => count($created),
        ]);
        return response()->json(['message' => count($created) . ' reusable questions added.', 'questions' => $created], 201);
    }

    /**
     * CREATE AN ASSESSMENT
     *
     * POST /api/courses/{course}/assessments
     * Body: { title, description, type, topic, total_points,
     *         time_limit_minutes, max_attempts, available_from,
     *         due_date, is_published }
     */
    public function store(Request $request, Course $course): JsonResponse
    {
        $user = $request->user();

        if (! $this->canManageCourse($user, $course)) {
            return response()->json(['message' => 'You do not have permission to create assessments.'], 403);
        }

        $validated = $request->validate([
            'title'              => ['required', 'string', 'max:255'],
            'description'        => ['nullable', 'string'],
            'type'               => ['required', 'in:quiz,long_exam,individual_activity,paper_based'],
            'topic'              => ['nullable', 'string', 'max:255'],
            'lesson_id'          => ['required', \Illuminate\Validation\Rule::exists('lessons', 'id')->where('course_id', $course->id)],
            'time_limit_minutes' => ['nullable', 'integer', 'min:1'],
            'max_attempts'       => ['required', 'integer', 'min:1'],
            'available_from'     => ['nullable', 'date'],
            'due_date'           => ['nullable', 'date'],
            'is_published'       => ['nullable', 'boolean'],
            'defer_publication'  => ['sometimes', 'boolean'],
            'score_visibility'   => ['nullable', 'in:immediate,instructor_release,hidden'],
            'assessment_stage'   => ['nullable', 'in:regular,pre_test,post_test'],
            'passing_score'      => ['nullable', 'numeric', 'min:0', 'max:100'],
            'allow_late_submissions' => ['sometimes', 'boolean'],
            'shuffle_questions' => ['sometimes', 'boolean'],
            'shuffle_choices' => ['sometimes', 'boolean'],
            'file' => ['sometimes', 'file', 'mimes:pdf,doc,docx,ppt,pptx', 'extensions:pdf,doc,docx,ppt,pptx', 'max:51200'],
        ]);

        $this->validateSchedule($validated);
        if ($request->hasFile('file') && !in_array($validated['type'], ['individual_activity', 'paper_based'], true)) {
            throw ValidationException::withMessages(['file' => 'Files can only be attached to file activities or paper-based assessments.']);
        }
        if ($validated['type'] === 'individual_activity' && (!empty($validated['is_published']) || !empty($validated['available_from'])) && empty($validated['defer_publication']) && !$request->hasFile('file')) {
            throw ValidationException::withMessages(['file' => 'Upload the activity file before publishing.']);
        }
        unset($validated['file']);

        // A scheduled assessment is published without a separate checkbox.
        // The multi-step creator defers publication until questions/files are saved.
        $publish = !empty($validated['available_from']) || ($validated['is_published'] ?? false);
        $validated['is_published'] = $publish && !($validated['defer_publication'] ?? false);
        unset($validated['defer_publication']);

        // Total points will be calculated from questions, set to 0 initially
        $validated['total_points'] = 0;

        $assessment = $course->assessments()->create($validated);
        \App\Models\ActivityLog::record($user, 'assessment.created', $course, 'assessment', $assessment->id, ['title' => $assessment->title]);
        $this->syncAssessmentCalendarEvent($assessment, $course, $user->id);

        if ($request->hasFile('file')) {
            $filePath = $this->uploadAssessmentFile($request->file('file'), $course->id, $assessment->id);
            if (!$filePath) {
                $assessment->delete();
                return response()->json(['message' => 'File upload failed. Please retry.'], 500);
            }
            $assessment->update([
                'file_path' => $filePath,
                'original_filename' => $this->safeFilename($request->file('file')->getClientOriginalName()),
            ]);
        }

        return response()->json([
            'message'    => 'Assessment created successfully.',
            'assessment' => $assessment,
        ], 201);
    }

    /**
     * VIEW A SINGLE ASSESSMENT WITH QUESTIONS
     *
     * GET /api/courses/{course}/assessments/{assessment}
     *
     * Students see questions WITHOUT correct answers.
     * Instructors see questions WITH correct answers.
     */
    public function show(Request $request, Course $course, Assessment $assessment): JsonResponse
    {
        $user = $request->user();

        if (! $this->canAccessCourse($user, $course)) {
            return response()->json(['message' => 'You do not have access to this course.'], 403);
        }

        if ($assessment->course_id !== $course->id) {
            return response()->json(['message' => 'Assessment not found in this course.'], 404);
        }

        if ($user->isStudent() && ! $assessment->is_published) {
            return response()->json(['message' => 'This assessment is not available yet.'], 403);
        }

        $assessment->load(['lesson:id,title,order', 'questions.matchingPairs']);

        if (!$user->isStudent()) {
            $assessment->load('questions.rubric.criteria.levels');
            $assessment->questions->each(fn ($q) => $q->makeVisible(['reference_text', 'reference_file', 'rubric']));
        }

        // Hide correct answers from students
        if ($user->isStudent()) {
            $assessment->questions->each(function ($question) {
                $question->makeHidden(['correct_answer', 'reference_text', 'reference_file', 'rubric']);
                // For matching questions, hide correct_match from students
                if ($question->type === 'matching' && $question->matchingPairs) {
                    $question->matchingPairs->each(function ($pair) {
                        $pair->makeHidden('correct_match');
                    });
                }
            });
        }

        return response()->json(['assessment' => $assessment]);
    }

    /**
     * UPDATE AN ASSESSMENT
     *
     * PUT /api/courses/{course}/assessments/{assessment}
     */
    public function update(Request $request, Course $course, Assessment $assessment): JsonResponse
    {
        $user = $request->user();

        if (! $this->canManageCourse($user, $course)) {
            return response()->json(['message' => 'You do not have permission to update assessments.'], 403);
        }

        if ($assessment->course_id !== $course->id) {
            return response()->json(['message' => 'Assessment not found in this course.'], 404);
        }

        $validated = $request->validate([
            'title'              => ['sometimes', 'string', 'max:255'],
            'description'        => ['nullable', 'string'],
            'type'               => ['sometimes', 'in:quiz,long_exam,individual_activity,paper_based'],
            'topic'              => ['nullable', 'string', 'max:255'],
            'lesson_id'          => ['sometimes', 'required', \Illuminate\Validation\Rule::exists('lessons', 'id')->where('course_id', $course->id)],
            'time_limit_minutes' => ['nullable', 'integer', 'min:1'],
            'max_attempts'       => ['sometimes', 'integer', 'min:1'],
            'available_from'     => ['nullable', 'date'],
            'due_date'           => ['nullable', 'date'],
            'is_published'       => ['sometimes', 'boolean'],
            'score_visibility'   => ['sometimes', 'in:immediate,instructor_release,hidden'],
            'assessment_stage'   => ['sometimes', 'in:regular,pre_test,post_test'],
            'passing_score'      => ['nullable', 'numeric', 'min:0', 'max:100'],
            'allow_late_submissions' => ['sometimes', 'boolean'],
            'shuffle_questions' => ['sometimes', 'boolean'],
            'shuffle_choices' => ['sometimes', 'boolean'],
            'file' => ['sometimes', 'file', 'mimes:pdf,doc,docx,ppt,pptx', 'extensions:pdf,doc,docx,ppt,pptx', 'max:51200'],
        ]);

        $this->validateSchedule($validated, $assessment);
        if ($request->hasFile('file') && !in_array($validated['type'] ?? $assessment->type, ['individual_activity', 'paper_based'], true)) {
            throw ValidationException::withMessages(['file' => 'Files can only be attached to file activities or paper-based assessments.']);
        }
        unset($validated['file']);
        if (($validated['is_published'] ?? $assessment->is_published) && ($validated['type'] ?? $assessment->type) === 'individual_activity'
            && !$assessment->file_path && !$assessment->questions()->exists() && !$request->hasFile('file')) {
            throw ValidationException::withMessages(['file' => 'Upload the activity file before publishing.']);
        }

        if ($validated['is_published'] ?? false) {
            foreach ($assessment->questions()->where('type', 'essay')->with('rubric.criteria.levels')->get() as $essay) {
                if (!$essay->rubric) {
                    throw ValidationException::withMessages(['rubric' => 'Save a grading rubric for every essay before publishing.']);
                }
                app(RubricService::class)->validate(app(RubricService::class)->snapshot($essay->rubric), (float) $essay->points);
            }
        }
        $assessment->update($validated);
        $assessment->refresh();

        if ($request->hasFile('file')) {
            abort_unless(in_array($assessment->type, ['individual_activity', 'paper_based'], true), 422);
            $oldPath = $assessment->publicStoragePath();
            $filePath = $this->uploadAssessmentFile($request->file('file'), $course->id, $assessment->id);
            if (!$filePath) return response()->json(['message' => 'File upload failed.'], 500);
            $assessment->update([
                'file_path' => $filePath,
                'original_filename' => $this->safeFilename($request->file('file')->getClientOriginalName()),
            ]);
            if ($oldPath && $oldPath !== $filePath) Storage::disk('public')->delete($oldPath);
        }

        // Recalculate total_points from questions
        $totalPoints = $assessment->questions()->sum('points');
        $assessment->update(['total_points' => $totalPoints]);
        $this->syncAssessmentCalendarEvent($assessment, $course, $user->id);
        \App\Models\ActivityLog::record($user, 'assessment.updated', $course, 'assessment', $assessment->id, ['title' => $assessment->title]);

        return response()->json([
            'message'    => 'Assessment updated successfully.',
            'assessment' => $assessment,
        ]);
    }

    /**
     * DELETE AN ASSESSMENT
     *
     * DELETE /api/courses/{course}/assessments/{assessment}
     */
    public function destroy(Request $request, Course $course, Assessment $assessment): JsonResponse
    {
        $user = $request->user();

        if (! $this->canManageCourse($user, $course)) {
            return response()->json(['message' => 'You do not have permission to delete assessments.'], 403);
        }

        if ($assessment->course_id !== $course->id) {
            return response()->json(['message' => 'Assessment not found in this course.'], 404);
        }

        $taskPath = $assessment->publicStoragePath();
        $submissionPaths = $assessment->submissions()->whereNotNull('file_path')->pluck('file_path')->all();
        \App\Models\ActivityLog::record($user, 'assessment.deleted', $course, 'assessment', $assessment->id, ['title' => $assessment->title]);
        $assessment->delete();
        if ($taskPath) Storage::disk('public')->delete($taskPath);
        if ($submissionPaths) Storage::disk('public')->delete($submissionPaths);

        return response()->json(['message' => 'Assessment deleted successfully.']);
    }

    // =============================================================
    // QUESTIONS
    // =============================================================

    /**
     * ADD A QUESTION TO AN ASSESSMENT
     *
     * POST /api/courses/{course}/assessments/{assessment}/questions
     * Body: { question_text, type, options, correct_answer, points, order }
     */
    public function addQuestion(Request $request, Course $course, Assessment $assessment): JsonResponse
    {
        $user = $request->user();

        if (! $this->canManageCourse($user, $course)) {
            return response()->json(['message' => 'You do not have permission to add questions.'], 403);
        }

        if ($assessment->course_id !== $course->id) {
            return response()->json(['message' => 'Assessment not found in this course.'], 404);
        }

        $validated = $request->validate([
            'question_text'  => ['required', 'string'],
            'type'           => ['required', 'in:multiple_choice,true_false,short_answer,essay,matching,enumeration'],
            'options'        => ['nullable', 'array'],
            'options.*'      => ['string'],
            'correct_answer' => ['nullable', 'string'],
            'points'         => ['nullable', 'integer', 'min:1'],
            'order'          => ['nullable', 'integer', 'min:0'],
            'matching_pairs'                 => ['nullable', 'array', 'min:2'],
            'matching_pairs.*.left_item'     => ['required_with:matching_pairs', 'string'],
            'matching_pairs.*.right_item'    => ['required_with:matching_pairs', 'string'],
            'matching_pairs.*.correct_match' => ['required_with:matching_pairs', 'string'],
            'reference_lesson_id'            => ['nullable', 'exists:lessons,id'],
            'reference_text'                 => ['nullable', 'string', 'max:24000'],
            'reference_file' => ['nullable', 'array'],
            'rubric' => ['nullable', 'array'],
        ]);

        // Require options for multiple choice
        if ($validated['type'] === 'multiple_choice') {
            if (empty($validated['options']) || count($validated['options']) < 2) {
                return response()->json(['message' => 'Multiple choice questions require at least 2 options.'], 422);
            }
            if (empty($validated['correct_answer'])) {
                return response()->json(['message' => 'Multiple choice questions require a correct answer.'], 422);
            }
        }

        // Require pairs for matching
        if ($validated['type'] === 'matching') {
            if (empty($validated['matching_pairs']) || count($validated['matching_pairs']) < 2) {
                return response()->json(['message' => 'Matching questions require at least 2 pairs.'], 422);
            }
        }
        if ($validated['type'] === 'enumeration' && empty($validated['correct_answer'])) {
            return response()->json(['message' => 'Enumeration questions require expected answers separated by commas or new lines.'], 422);
        }

        // Auto-set order if not provided
        if (! isset($validated['order'])) {
            $validated['order'] = $assessment->questions()->count();
        }

        $rubricData = $this->questionRubric($validated, $assessment);
        unset($validated['rubric']);
        $question = DB::transaction(function () use ($assessment, $validated, $rubricData, $user) {
            $question = $assessment->questions()->create($validated);
            if ($rubricData) app(RubricService::class)->save($question, $rubricData, $user->id);
            return $question;
        });

        // Create matching pairs if this is a matching question
        if ($validated['type'] === 'matching' && !empty($validated['matching_pairs'])) {
            foreach ($validated['matching_pairs'] as $index => $pairData) {
                $question->matchingPairs()->create([
                    'left_item'     => $pairData['left_item'],
                    'right_item'    => $pairData['right_item'],
                    'correct_match' => $pairData['correct_match'],
                    'order'         => $index,
                ]);
            }
            // Reload pairs for the response
            $question->load('matchingPairs');
        }

        // Recalculate assessment total_points
        $assessment->update(['total_points' => $assessment->questions()->sum('points')]);

        return response()->json([
            'message'  => 'Question added successfully.',
            'question' => $question,
        ], 201);
    }

    /**
     * ADD MULTIPLE QUESTIONS AT ONCE (BULK)
     *
     * POST /api/courses/{course}/assessments/{assessment}/questions/bulk
     * Body: { questions: [ { question_text, type, options, correct_answer, points }, ... ] }
     *
     * Faster than adding one at a time when creating a full quiz.
     */
    public function addQuestionsBulk(Request $request, Course $course, Assessment $assessment): JsonResponse
    {
        $user = $request->user();

        if (! $this->canManageCourse($user, $course)) {
            return response()->json(['message' => 'You do not have permission to add questions.'], 403);
        }

        if ($assessment->course_id !== $course->id) {
            return response()->json(['message' => 'Assessment not found in this course.'], 404);
        }

        $validated = $request->validate([
            'questions'                  => ['required', 'array', 'min:1'],
            'questions.*.question_text'  => ['required', 'string'],
            'questions.*.type'           => ['required', 'in:multiple_choice,true_false,short_answer,essay,matching,enumeration'],
            'questions.*.options'        => ['nullable', 'array'],
            'questions.*.correct_answer' => ['nullable', 'string'],
            'questions.*.points'         => ['nullable', 'integer', 'min:1'],
            'questions.*.matching_pairs'                 => ['nullable', 'array', 'min:2'],
            'questions.*.matching_pairs.*.left_item'     => ['nullable', 'string'],
            'questions.*.matching_pairs.*.right_item'    => ['nullable', 'string'],
            'questions.*.matching_pairs.*.correct_match' => ['nullable', 'string'],
            'questions.*.reference_lesson_id'            => ['nullable', 'exists:lessons,id'],
            'questions.*.reference_text'                 => ['nullable', 'string', 'max:24000'],
            'questions.*.reference_file' => ['nullable', 'array'],
            'questions.*.rubric' => ['nullable', 'array'],
        ]);

        // Validate the entire batch before creating any question.
        foreach ($validated['questions'] as &$data) {
            // Some clients submit an empty string for an unselected lesson.
            // Normalize it explicitly because this app's middleware stack does
            // not convert empty strings to null before database persistence.
            $data['reference_lesson_id'] = filled($data['reference_lesson_id'] ?? null)
                ? (int) $data['reference_lesson_id']
                : null;
            $data['reference_text'] = filled($data['reference_text'] ?? null)
                ? trim($data['reference_text'])
                : null;

            if (($data['type'] ?? null) === 'enumeration' && empty($data['correct_answer'])) {
                throw ValidationException::withMessages(['questions' => 'Enumeration questions need at least one expected answer.']);
            }
            $data['rubric'] = $this->questionRubric($data, $assessment);
        }
        unset($data);
        $created = DB::transaction(function () use ($validated, $assessment, $user) {
            $startOrder = $assessment->questions()->count();
            $created = [];
            foreach ($validated['questions'] as $index => $questionData) {
                $questionData['order'] = $startOrder + $index;
                $pairs = $questionData['matching_pairs'] ?? [];
                $rubric = $questionData['rubric'];
                unset($questionData['matching_pairs'], $questionData['rubric']);
                $question = $assessment->questions()->create($questionData);
                if ($rubric) app(RubricService::class)->save($question, $rubric, $user->id);
                if ($question->type === 'matching') {
                    foreach ($pairs as $order => $pair) {
                        $question->matchingPairs()->create([
                            'left_item' => $pair['left_item'], 'right_item' => $pair['right_item'],
                            'correct_match' => $pair['correct_match'] ?? $pair['right_item'], 'order' => $order,
                        ]);
                    }
                    $question->load('matchingPairs');
                }
                $created[] = $question;
            }
            return $created;
        });

        // Recalculate assessment total_points
        $assessment->update(['total_points' => $assessment->questions()->sum('points')]);

        return response()->json([
            'message'   => count($created) . ' questions added successfully.',
            'questions' => $created,
        ], 201);
    }

    /**
     * UPDATE A QUESTION
     *
     * PUT /api/courses/{course}/assessments/{assessment}/questions/{question}
     */
    public function updateQuestion(Request $request, Course $course, Assessment $assessment, Question $question): JsonResponse
    {
        $user = $request->user();

        if (! $this->canManageCourse($user, $course)) {
            return response()->json(['message' => 'You do not have permission to update questions.'], 403);
        }

        if ($question->assessment_id !== $assessment->id || $assessment->course_id !== $course->id) {
            return response()->json(['message' => 'Question not found in this assessment.'], 404);
        }

        $validated = $request->validate([
            'question_text'  => ['sometimes', 'string'],
            'type'           => ['sometimes', 'in:multiple_choice,true_false,short_answer,essay,matching,enumeration'],
            'options'        => ['nullable', 'array'],
            'correct_answer' => ['nullable', 'string'],
            'points'         => ['sometimes', 'integer', 'min:1'],
            'order'          => ['sometimes', 'integer', 'min:0'],
            'matching_pairs'                 => ['nullable', 'array', 'min:2'],
            'matching_pairs.*.left_item'     => ['required_with:matching_pairs', 'string'],
            'matching_pairs.*.right_item'    => ['required_with:matching_pairs', 'string'],
            'matching_pairs.*.correct_match' => ['required_with:matching_pairs', 'string'],
            'reference_lesson_id'            => ['nullable', 'exists:lessons,id'],
            'reference_text'                 => ['nullable', 'string', 'max:24000'],
            'reference_file' => ['nullable', 'array'],
            'rubric' => ['nullable', 'array'],
        ]);

        $effective = array_merge($question->getAttributes(), $validated);
        $effective['reference_file'] = $validated['reference_file'] ?? $question->reference_file;
        if (($effective['type'] ?? $question->type) === 'enumeration' && empty($effective['correct_answer'])) {
            throw ValidationException::withMessages(['correct_answer' => 'Enumeration questions need at least one expected answer.']);
        }
        if (!array_key_exists('rubric', $validated) && $question->rubric) {
            $effective['rubric'] = app(RubricService::class)->snapshot($question->rubric);
        }
        $rubric = $this->questionRubric($effective, $assessment);
        $saveRubric = array_key_exists('rubric', $validated);
        unset($validated['rubric']);
        DB::transaction(function () use ($question, $validated, $rubric, $saveRubric, $user) {
            $question->update($validated);
            if ($saveRubric && $rubric) app(RubricService::class)->save($question, $rubric, $user->id);
            elseif ($saveRubric || $question->type !== 'essay') $question->rubric()->delete();
        });


        // Update matching pairs if provided and this is a matching question
        if (isset($validated['matching_pairs']) && $question->type === 'matching') {
            // Delete existing pairs
            $question->matchingPairs()->delete();
            
            // Create new pairs
            foreach ($validated['matching_pairs'] as $index => $pairData) {
                $question->matchingPairs()->create([
                    'left_item'     => $pairData['left_item'],
                    'right_item'    => $pairData['right_item'],
                    'correct_match' => $pairData['correct_match'],
                    'order'         => $index,
                ]);
            }
            
            // Reload pairs for the response
            $question->load('matchingPairs');
        }

        // Recalculate assessment total_points
        $question->assessment->update(['total_points' => $question->assessment->questions()->sum('points')]);

        return response()->json([
            'message'  => 'Question updated successfully.',
            'question' => $question,
        ]);
    }

    /**
     * DELETE A QUESTION
     *
     * DELETE /api/courses/{course}/assessments/{assessment}/questions/{question}
     */
    public function deleteQuestion(Request $request, Course $course, Assessment $assessment, Question $question): JsonResponse
    {
        $user = $request->user();

        if (! $this->canManageCourse($user, $course)) {
            return response()->json(['message' => 'You do not have permission to delete questions.'], 403);
        }

        if ($question->assessment_id !== $assessment->id) {
            return response()->json(['message' => 'Question not found in this assessment.'], 404);
        }

        $assessmentId = $question->assessment_id;
        $question->delete();

        // Recalculate assessment total_points
        $assessment = Assessment::find($assessmentId);
        if ($assessment) {
            $assessment->update(['total_points' => $assessment->questions()->sum('points')]);
        }

        return response()->json(['message' => 'Question deleted successfully.']);
    }

    /** Upload or replace the file provided by the instructor. */
    public function uploadFile(Request $request, Course $course, Assessment $assessment): JsonResponse
    {
        abort_unless($assessment->course_id === $course->id, 404);
        abort_unless($this->canManageCourse($request->user(), $course), 403);
        abort_unless(in_array($assessment->type, ['individual_activity', 'paper_based'], true), 422);
        $validated = $request->validate([
            'file' => ['required', 'file', 'mimes:pdf,doc,docx,ppt,pptx', 'extensions:pdf,doc,docx,ppt,pptx', 'max:51200'],
        ]);
        $oldPath = $assessment->publicStoragePath();
        $filePath = $this->uploadAssessmentFile($validated['file'], $course->id, $assessment->id);
        if (!$filePath) return response()->json(['message' => 'File upload failed.'], 500);
        $assessment->update([
            'file_path' => $filePath,
            'original_filename' => $this->safeFilename($validated['file']->getClientOriginalName()),
        ]);
        if ($oldPath && $oldPath !== $filePath) Storage::disk('public')->delete($oldPath);
        return response()->json(['file_url' => $assessment->fresh()->file_url]);
    }

    public function downloadFile(Request $request, Course $course, Assessment $assessment)
    {
        abort_unless($assessment->course_id === $course->id, 404);
        abort_unless($this->canAccessCourse($request->user(), $course), 403);
        abort_if($request->user()->isStudent() && !$assessment->is_published, 403);
        $path = $assessment->publicStoragePath();
        abort_unless($path && Storage::disk('public')->exists($path), 404);
        return Storage::disk('public')->download($path, $assessment->downloadName());
    }

    private function safeFilename(string $name): string
    {
        return mb_substr(preg_replace('/[\x00-\x1F\x7F]/u', '', basename(str_replace('\\', '/', $name))), 0, 255);
    }

    /** Extract a reviewable quiz draft. Do not publish, save questions, or expose the source PDF. */
    public function importPdf(Request $request, Course $course, Assessment $assessment): JsonResponse
    {
        abort_unless($this->canManageCourse($request->user(), $course), 403);
        abort_unless($assessment->course_id === $course->id, 404);
        $validated = $request->validate(['file' => ['required', 'file', 'mimes:pdf', 'extensions:pdf', 'max:10240']]);
        $draft = app(\App\Services\PdfQuizImportService::class)->extract($validated['file']);
        return response()->json($draft + ['filename' => $validated['file']->getClientOriginalName()]);
    }

    /**
     * RELEASE SCORES FOR AN ASSESSMENT
     *
     * POST /api/courses/{course}/assessments/{assessment}/release-scores
     *
     * Releases scores for assessments with 'instructor_release' visibility.
     */
    public function releaseScores(Request $request, Course $course, Assessment $assessment): JsonResponse
    {
        $user = $request->user();

        if (! $this->canManageCourse($user, $course)) {
            return response()->json(['message' => 'You do not have permission to release scores.'], 403);
        }

        if ($assessment->course_id !== $course->id) {
            return response()->json(['message' => 'Assessment not found in this course.'], 404);
        }

        if ($assessment->score_visibility !== 'instructor_release') {
            return response()->json([
                'message' => 'This assessment does not have instructor_release visibility.',
            ], 422);
        }

        if ($assessment->scores_released_at) {
            return response()->json([
                'message' => 'Scores have already been released for this assessment.',
            ], 422);
        }

        $assessment->update([
            'scores_released_at' => now(),
        ]);

        return response()->json([
            'message'    => 'Scores released successfully.',
            'assessment' => $assessment,
        ]);
    }

    /**
     * GENERATE AN EDITABLE RUBRIC DRAFT (does not save it)
     *
     * POST /api/courses/{course}/assessments/{assessment}/rubric/generate
     *
     * Only the teacher's subsequent save activates the rubric.
     */
    public function generateRubric(Request $request, Course $course, Assessment $assessment): JsonResponse
    {
        if (!$this->canManageCourse($request->user(), $course)) abort(403);
        if ($assessment->course_id !== $course->id) abort(404);
        $data = $request->validate([
            'question_text' => ['required', 'string', 'max:10000'],
            'points' => ['required', 'integer', 'min:1', 'max:999'],
            'reference_text' => ['nullable', 'string', 'max:24000'],
            'reference_lesson_id' => ['nullable', 'integer'],
            'instructions' => ['nullable', 'string', 'max:4000'],
            'learning_objective' => ['nullable', 'string', 'max:4000'],
        ]);
        $reference = app(EssayReferenceService::class)->resolve($data, $course->id);
        if (trim($reference['text']) === '') {
            throw ValidationException::withMessages(['reference' => 'Attach readable reference content before generating a rubric.']);
        }
        $aiResponse = null;
        try {
            $aiResponse = Http::timeout(60)->post(rtrim(env('AI_SERVICE_URL', 'http://127.0.0.1:8001'), '/') . '/generate-rubric', [
                'question' => $data['question_text'], 'max_points' => $data['points'],
                'reference_material' => $reference['text'],
                'instructions' => $data['instructions'] ?? $assessment->description ?? '',
                'learning_objective' => $data['learning_objective'] ?? '',
            ]);
            $response = $aiResponse->throw()->json();
            $response['source'] = 'ai_generated';
            $draft = app(RubricService::class)->validate($response, (float) $data['points']);
            // A generated draft is never saved or activated until the teacher saves it.
            return response()->json(['rubric' => $draft, 'reference_truncated' => $reference['truncated']]);
        } catch (\Throwable $e) {
            \Log::warning('Rubric generation failed', [
                'course_id' => $course->id, 'assessment_id' => $assessment->id,
                'reference_type' => $reference['type'], 'reference_length' => mb_strlen($reference['text']),
                'ai_http_status' => $aiResponse?->status(), 'exception_type' => get_class($e),
                'invalid_fields' => $e instanceof ValidationException ? array_keys($e->errors()) : [],
            ]);
            if (in_array($aiResponse?->status(), [429, 503], true)) {
                return response()->json(['message' => 'AI rubric generation is temporarily unavailable or busy. Please try again shortly.'], 503)
                    ->header('Retry-After', '60');
            }
            return response()->json(['message' => 'AI could not generate a valid rubric. Try again or create one manually.'], 502);
        }
    }

    /** Generate an instructor-reviewed draft from readable lesson material. */
    public function generateQuizDraft(Request $request, Course $course, Assessment $assessment): JsonResponse
    {
        $user = $request->user();
        if (!$this->canManageCourse($user, $course) || $assessment->course_id !== $course->id) {
            return response()->json(['message' => 'You cannot generate questions for this assessment.'], 403);
        }
        $data = $request->validate([
            'lesson_id' => ['required', 'integer', \Illuminate\Validation\Rule::exists('lessons', 'id')->where('course_id', $course->id)],
            'question_count' => ['nullable', 'integer', 'min:1', 'max:20'],
            'instructions' => ['nullable', 'string', 'max:1000'],
        ]);
        $lesson = \App\Models\Lesson::with('materials')->findOrFail($data['lesson_id']);
        $materialChunks = [];
        foreach ($lesson->materials as $material) {
            $context = app(\App\Services\MaterialContextService::class)->resolve($material);
            if ($context['has_text']) $materialChunks[] = "## {$material->title}\n{$context['extracted_text']}";
        }
        if ($materialChunks === []) {
            return response()->json(['message' => 'This lesson has no readable material. Upload a text-based PDF, DOCX, PPTX, or TXT file first.'], 422);
        }
        $chunks = ["## Lesson context\nTitle: {$lesson->title}\nTopic: {$lesson->topic}\nDescription: {$lesson->description}", ...$materialChunks];
        $source = mb_substr(implode("\n\n", $chunks), 0, 24000);
        $response = null;
        try {
            $response = Http::timeout(75)->post(rtrim(env('AI_SERVICE_URL', 'http://127.0.0.1:8001'), '/') . '/generate-quiz-draft', [
                'source_text' => $source,
                'question_count' => $data['question_count'] ?? 5,
                'instructions' => $data['instructions'] ?? '',
            ]);
            if (in_array($response->status(), [429, 503], true)) {
                $retryAfter = max(1, (int) ($response->header('Retry-After') ?: 60));
                $retryEstimated = $response->header('X-Retry-Source') !== 'provider';
                $detail = strtolower((string) $response->json('detail', ''));
                $message = str_contains($detail, 'timed out')
                    ? 'The AI provider took too long to respond. Wait briefly, then try again.'
                    : 'The AI provider is busy or has reached a temporary request limit. Wait before trying again.';
                return response()->json([
                    'message' => $message,
                    'retry_after_seconds' => $retryAfter,
                    'retry_estimated' => $retryEstimated,
                ], 503)->header('Retry-After', (string) $retryAfter);
            }
            if (in_array($response->status(), [401, 403], true)) {
                return response()->json(['message' => 'The AI service rejected its provider credentials. An administrator needs to check the AI service configuration.'], 502);
            }
            $response->throw();
            $questions = $response->json('questions');
            if (!is_array($questions) || count($questions) < 1) {
                return response()->json(['message' => 'AI returned an invalid question draft.'], 502);
            }
            return response()->json(['questions' => $questions, 'lesson_id' => $lesson->id, 'source_material_count' => count($materialChunks)]);
        } catch (\Throwable $error) {
            \Illuminate\Support\Facades\Log::warning('Lesson quiz generation failed', [
                'course_id' => $course->id, 'assessment_id' => $assessment->id, 'lesson_id' => $lesson->id,
                'source_characters' => mb_strlen($source), 'exception_type' => get_class($error),
                'http_status' => $error instanceof \Illuminate\Http\Client\RequestException ? $error->response?->status() : null,
            ]);
            if ($error instanceof \Illuminate\Http\Client\ConnectionException) {
                return response()->json([
                    'message' => 'The AI service could not be reached. Wait briefly and retry; if it continues, check the AI service deployment.',
                    'retry_after_seconds' => 30,
                    'retry_estimated' => true,
                ], 503)
                    ->header('Retry-After', '30');
            }
            return response()->json(['message' => 'The AI service did not return a usable draft. Check its deployment logs and try again.'], 502);
        }
    }

    private function questionRubric(array $data, Assessment $assessment): ?array
    {
        app(EssayReferenceService::class)->resolve($data, $assessment->course_id);
        if (($data['type'] ?? '') !== 'essay') return null;
        if (!empty($data['rubric'])) {
            return app(RubricService::class)->validate($data['rubric'], (float) ($data['points'] ?? 1));
        }
        if ($assessment->is_published) {
            throw ValidationException::withMessages(['rubric' => 'Save a rubric before adding an essay to a published assessment.']);
        }
        return null;
    }

    public function saveRubric(Request $request, Course $course, Assessment $assessment, Question $question): JsonResponse
    {
        $user = $request->user();

        if (! $this->canManageCourse($user, $course)) {
            return response()->json(['message' => 'You do not have permission to manage rubrics.'], 403);
        }

        if ($question->assessment_id !== $assessment->id || $assessment->course_id !== $course->id) {
            return response()->json(['message' => 'Question not found in this assessment.'], 404);
        }

        if ($question->type !== 'essay') {
            return response()->json(['message' => 'Rubrics can only be created for essay questions.'], 422);
        }

        $data = $request->all();
        $rubric = app(RubricService::class)->save($question, $data, $user->id);

        return response()->json([
            'message' => 'Rubric saved successfully.',
            'rubric'  => $rubric,
        ], 201);
    }

    /**
     * GET RUBRIC FOR A QUESTION
     *
     * GET /api/courses/{course}/assessments/{assessment}/questions/{question}/rubric
     */
    public function getRubric(Request $request, Course $course, Assessment $assessment, Question $question): JsonResponse
    {
        $user = $request->user();

        if (! $this->canManageCourse($user, $course)) {
            return response()->json(['message' => 'You do not have access to this course.'], 403);
        }

        if ($question->assessment_id !== $assessment->id || $assessment->course_id !== $course->id) {
            return response()->json(['message' => 'Question not found in this assessment.'], 404);
        }

        $rubric = $question->rubric()?->with('criteria.levels')->first();

        if (! $rubric) {
            return response()->json(null);
        }

        return response()->json($rubric);
    }

    /**
     * DELETE RUBRIC FOR A QUESTION
     *
     * DELETE /api/courses/{course}/assessments/{assessment}/questions/{question}/rubric
     */
    public function deleteRubric(Request $request, Course $course, Assessment $assessment, Question $question): JsonResponse
    {
        $user = $request->user();

        if (! $this->canManageCourse($user, $course)) {
            return response()->json(['message' => 'You do not have permission to delete rubrics.'], 403);
        }

        if ($question->assessment_id !== $assessment->id || $assessment->course_id !== $course->id) {
            return response()->json(['message' => 'Question not found in this assessment.'], 404);
        }

        $rubric = $question->rubric()?->first();

        if (! $rubric) {
            return response()->json(['message' => 'No rubric found for this question.'], 404);
        }

        if ($assessment->is_published && $question->type === 'essay') {
            throw ValidationException::withMessages(['rubric' => 'Unpublish the assessment before removing its essay rubric.']);
        }
        $rubric->delete();

        return response()->json(['message' => 'Rubric deleted successfully.']);
    }

    // -------------------------------------------------------
    // HELPER METHODS
    // -------------------------------------------------------

    private function canAccessCourse($user, $course): bool
    {
        if ($user->isAdmin()) return true;
        if ($user->isInstructor() && $course->instructor_id === $user->id) return true;
        if ($user->isStudent()) {
            return Enrollment::where('user_id', $user->id)
                ->where('course_id', $course->id)
                ->where('status', 'active')
                ->exists();
        }
        return false;
    }

    private function canManageCourse($user, $course): bool
    {
        if ($user->isAdmin()) return true;
        if ($user->isInstructor() && $course->instructor_id === $user->id) return true;
        return false;
    }

    /** Store an instructor assessment file on the persistent public disk. */
    private function uploadAssessmentFile($file, int $courseId, int $assessmentId): ?string
    {
        try {
            $folder = "assessments/course_{$courseId}/assessment_{$assessmentId}";
            return $file->store($folder, 'public') ?: null;
        } catch (\Exception $e) {
            \Log::error('Assessment file upload failed', ['error' => $e->getMessage()]);
            return null;
        }
    }

    /**
     * UPLOAD REFERENCE FILE FOR ESSAY QUESTIONS
     *
     * POST /api/courses/{course}/upload-reference-text
     * Body: { reference_file }
     *
     * Uploads file, extracts text, and returns extracted text for AI grading reference.
     */
    public function uploadReferenceText(Request $request, Course $course): JsonResponse
    {
        try {
            \Log::info('uploadReferenceText: Request received', [
                'course_id' => $course->id,
                'user_id' => $request->user()->id,
                'has_file' => $request->hasFile('reference_file')
            ]);

            $user = $request->user();

            if (!$this->canManageCourse($user, $course)) {
                \Log::warning('uploadReferenceText: Unauthorized user');
                return response()->json(['message' => 'Only instructors can upload reference files.'], 403);
            }

            \Log::info('uploadReferenceText: Starting file validation');
            $validated = $request->validate([
                'reference_file' => ['required', 'file', 'mimes:pdf,doc,docx,txt', 'max:10240'], // 10MB max
            ]);
            \Log::info('uploadReferenceText: File validation passed');

            $file = $validated['reference_file'];
            \Log::info('uploadReferenceText: File details', [
                'name' => $file->getClientOriginalName(),
                'size' => $file->getSize(),
                'mime' => $file->getMimeType(),
                'extension' => $file->getClientOriginalExtension()
            ]);

            $extractedText = app(DocumentTextService::class)->extract($file);

            \Log::info('uploadReferenceText: Extraction complete', ['course_id' => $course->id, 'extracted_text_length' => mb_strlen($extractedText)]);
            return response()->json([
                'success' => true,
                'extracted_text' => $extractedText,
                'filename' => $file->getClientOriginalName(),
                'reference_file' => ['filename' => $file->getClientOriginalName(), 'sha256' => hash_file('sha256', $file->getRealPath())],
                'file_size' => $file->getSize(),
            ]);

        } catch (\Illuminate\Validation\ValidationException $e) {
            \Log::error('uploadReferenceText: Validation exception', [
                'errors' => $e->errors(),
                'message' => $e->getMessage()
            ]);
            return response()->json([
                'success' => false,
                'message' => 'File validation failed',
                'errors' => $e->errors(),
            ], 422);
        } catch (\Exception $e) {
            \Log::error('uploadReferenceText: General exception', [
                'error' => $e->getMessage(),
                'class' => get_class($e),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'trace' => $e->getTraceAsString()
            ]);
            
            return response()->json([
                'success' => false,
                'message' => 'Failed to extract text from file. Please try again or paste text manually.',
            ], 500);
        }
    }
    private function validateSchedule(array $values, ?Assessment $assessment = null): void
    {
        $open = array_key_exists('available_from', $values) ? $values['available_from'] : $assessment?->available_from;
        $due = array_key_exists('due_date', $values) ? $values['due_date'] : $assessment?->due_date;
        if ($open && $due && \Carbon\Carbon::parse($due)->lte(\Carbon\Carbon::parse($open))) {
            throw ValidationException::withMessages(['due_date' => 'The due date must be after the opening date.']);
        }
    }

    private function syncAssessmentCalendarEvent(Assessment $assessment, Course $course, int $userId): void
    {
        // Older installations and focused test schemas may not have calendar events yet.
        if (!\Illuminate\Support\Facades\Schema::hasTable('calendar_events')) return;
        $date = $assessment->due_date ?? $assessment->available_from;
        if (!$date) {
            CalendarEvent::where('assessment_id', $assessment->id)->delete();
            return;
        }

        $eventType = match ($assessment->type) {
            'long_exam' => 'exam',
            'individual_activity' => 'activity',
            default => 'quiz',
        };
        $when = $assessment->due_date ? 'Due' : 'Available';
        $color = match ($eventType) {
            'exam' => '#918080',
            'activity' => '#7d9182',
            default => '#7c879a',
        };

        CalendarEvent::updateOrCreate(
            ['assessment_id' => $assessment->id],
            [
                'course_id' => $course->id,
                'user_id' => $userId,
                'title' => "{$when}: {$assessment->title}",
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
