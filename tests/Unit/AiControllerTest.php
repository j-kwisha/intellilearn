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
        ], 3);

        $this->assertTrue($insufficient);
    }

    public function test_student_with_recorded_activity_can_be_assessed(): void
    {
        $method = new \ReflectionMethod(AiController::class, 'hasInsufficientData');

        $insufficient = $method->invoke(new AiController(), [
            'quiz_avg' => 0,
            'login_count' => 1,
            'submission_rate' => 0.0,
            'missed_tasks' => 3,
        ], 3);

        $this->assertFalse($insufficient);
    }
}
