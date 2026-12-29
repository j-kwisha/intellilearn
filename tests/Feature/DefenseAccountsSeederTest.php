<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Enrollment;
use App\Models\User;
use Database\Seeders\DefenseAccountsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class DefenseAccountsSeederTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        RefreshDatabaseState::$migrated = false;
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        RefreshDatabaseState::$migrated = false;
        RefreshDatabaseState::$inMemoryConnections = [];
    }

    protected function migrateFreshUsing(): array
    {
        return ['--path' => array_values(array_filter(
            glob('database/migrations/*.php'),
            fn ($path) => ! str_ends_with($path, '2026_10_04_180000_add_docx_to_lesson_materials_type.php'),
        ))];
    }

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'presentation.defense_accounts_password' => 'DefenseAccounts2026!',
            'presentation.defense_email_owner' => 'jkwisha.dev',
            'presentation.defense_email_domain' => 'intellilearn.test',
        ]);
    }

    public function test_it_creates_four_realistically_named_classes_with_forty_students_each(): void
    {
        $this->seed(DefenseAccountsSeeder::class);

        $accounts = User::where('email', 'like', '%@intellilearn.test')->get();
        $this->assertCount(164, $accounts);
        $this->assertSame(4, $accounts->where('role', 'instructor')->count());
        $this->assertSame(160, $accounts->where('role', 'student')->count());
        $this->assertTrue($accounts->every(fn (User $user) => $user->hasVerifiedEmail() && $user->is_active));
        $this->assertTrue($accounts->every(fn (User $user) => str_ends_with($user->email, '@intellilearn.test')));
        $this->assertTrue($accounts->every(fn (User $user) => ! preg_match('/^(student|instructor)\s*\d+$/i', $user->full_name)));
        $this->assertTrue($accounts->every(fn (User $user) => ! preg_match('/\+(student|instructor)\d+@/i', $user->email)));
        $this->assertTrue($accounts->where('role', 'student')->every(fn (User $user) => preg_match('/^26-\d{4}$/', $user->student_id)));

        foreach (DefenseAccountsSeeder::COURSES as [$code, $name, $section]) {
            $course = Course::where('code', $code)->with('instructor')->firstOrFail();
            $this->assertSame($name, $course->name);
            $this->assertSame($section, $course->section);
            $this->assertTrue($course->instructor->isInstructor());
            $this->assertSame(40, Enrollment::where('course_id', $course->id)->where('status', 'active')->count());
        }

        $this->assertSame(160, Enrollment::count());
    }

    public function test_reseeding_does_not_duplicate_accounts_or_replace_changed_passwords(): void
    {
        $this->seed(DefenseAccountsSeeder::class);
        $student = User::where('role', 'student')->firstOrFail();
        $student->update(['password' => 'StudentChanged2026!']);

        $this->seed(DefenseAccountsSeeder::class);

        $this->assertSame(164, User::count());
        $this->assertSame(4, Course::count());
        $this->assertSame(160, Enrollment::count());
        $this->assertTrue(Hash::check('StudentChanged2026!', $student->fresh()->password));
    }

    public function test_reseeding_migrates_legacy_gmail_aliases_without_replacing_the_user(): void
    {
        $legacy = User::factory()->create([
            'first_name' => 'Elena',
            'last_name' => 'Marquez',
            'email' => 'jkwisha.dev+elena.marquez.instructor@gmail.com',
            'role' => 'instructor',
        ]);

        $this->seed(DefenseAccountsSeeder::class);

        $this->assertSame($legacy->id, User::where('email', 'elena.marquez.instructor@intellilearn.test')->firstOrFail()->id);
        $this->assertDatabaseMissing('users', ['email' => 'jkwisha.dev+elena.marquez.instructor@gmail.com']);
        $this->assertSame(164, User::count());
    }

    public function test_password_must_be_supplied_outside_source_control(): void
    {
        config(['presentation.defense_accounts_password' => null]);

        $this->expectException(ValidationException::class);
        $this->seed(DefenseAccountsSeeder::class);
    }
}
