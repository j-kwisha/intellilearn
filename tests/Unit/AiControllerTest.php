<?php

namespace Tests\Unit;

use App\Http\Controllers\AiController;
use PHPUnit\Framework\TestCase;

class AiControllerTest extends TestCase
{
    public function test_float_zero_metrics_leave_a_new_student_not_assessed(): void
    {
        $method = new \ReflectionMethod(AiController::class, 'hasInsufficientData');

        $insufficient = $method->invoke(new AiController(), [
            'quiz_avg' => 0,
            'login_count' => 0,
            'submission_rate' => 0.0,
            'missed_tasks' => 3,
            'submission_count' => 0,
        ], 3);

        $this->assertTrue($insufficient);
    }

    public function test_one_or_two_course_assessments_are_not_enough_for_a_risk_label(): void
    {
        $method = new \ReflectionMethod(AiController::class, 'hasInsufficientData');

        $insufficient = $method->invoke(new AiController(), [
            'quiz_avg' => 85,
            'login_count' => 2,
            'submission_rate' => 1.0,
            'missed_tasks' => 0,
            'submission_count' => 2,
        ], 2);

        $this->assertTrue($insufficient);
    }

    public function test_only_one_completed_assessment_is_not_enough_for_a_risk_label(): void
    {
        $method = new \ReflectionMethod(AiController::class, 'hasInsufficientData');

        $insufficient = $method->invoke(new AiController(), [
            'quiz_avg' => 40,
            'login_count' => 1,
            'submission_rate' => 0.33,
            'missed_tasks' => 2,
            'submission_count' => 1,
        ], 3);

        $this->assertTrue($insufficient);
    }

    public function test_three_course_assessments_and_two_completions_allow_assessment(): void
    {
        $method = new \ReflectionMethod(AiController::class, 'hasInsufficientData');

        $insufficient = $method->invoke(new AiController(), [
            'quiz_avg' => 75,
            'login_count' => 2,
            'submission_rate' => 0.67,
            'missed_tasks' => 1,
            'submission_count' => 2,
        ], 3);

        $this->assertFalse($insufficient);
    }
}
