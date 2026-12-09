<?php

namespace Database\Seeders;

use App\Models\Course;
use App\Models\Enrollment;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class DefenseAccountsSeeder extends Seeder
{
    public const INSTRUCTORS = [
        ['Elena', 'Marquez'],
        ['Rafael', 'Dominguez'],
        ['Bianca', 'Soriano'],
        ['Victor', 'Alonzo'],
    ];

    public const COURSES = [
        ['DEF-IT411', 'Advanced Web Systems', 'BSIT 4A', 'WEB411A'],
        ['DEF-IT412', 'Applied Data Analytics', 'BSIT 4B', 'DATA412B'],
        ['DEF-IT413', 'Systems Analysis and Design', 'BSIT 4C', 'SAD413C'],
        ['DEF-IT414', 'Network Administration', 'BSIT 4D', 'NET414D'],
    ];

    private const FIRST_NAMES = [
        'Andrea', 'Joshua', 'Camille', 'Nathan', 'Sofia',
        'Miguel', 'Alyssa', 'Daniel', 'Beatrice', 'Gabriel',
        'Isabel', 'Marco', 'Patricia', 'Luis', 'Clarisse',
        'Paolo', 'Nicole', 'Vincent', 'Trisha', 'Emmanuel',
    ];

    private const LAST_NAMES = [
        'Santos', 'Reyes', 'Dela Cruz', 'Garcia',
        'Mendoza', 'Flores', 'Navarro', 'Ramos',
    ];

    public function run(): void
    {
        $password = (string) config('presentation.defense_accounts_password');
        Validator::make(['password' => $password], [
            'password' => ['required', 'string', 'min:12', 'regex:/[A-Z]/', 'regex:/[a-z]/', 'regex:/[0-9]/', 'regex:/[^A-Za-z0-9]/'],
        ], [
            'password.required' => 'Set DEFENSE_ACCOUNTS_PASSWORD before running DefenseAccountsSeeder.',
        ])->validate();

        $owner = Str::lower(trim((string) config('presentation.defense_email_owner', 'jkwisha.dev')));
        Validator::make(['owner' => $owner.'@gmail.com'], ['owner' => ['required', 'email']])->validate();

        DB::transaction(function () use ($password, $owner): void {
            $courses = [];
            foreach (self::INSTRUCTORS as $index => [$firstName, $lastName]) {
                $email = $this->gmailAlias($owner, $firstName, $lastName, 'instructor');
                $instructor = $this->account($email, $firstName, $lastName, 'instructor', $password, [
                    'year_level' => null,
                    'section' => null,
                    'student_id' => null,
                ]);

                [$code, $name, $section, $joinCode] = self::COURSES[$index];
                $courses[$index] = Course::updateOrCreate(['code' => $code], [
                    'name' => $name,
                    'description' => "Fourth-year course managed by {$instructor->full_name} for {$section}.",
                    'instructor_id' => $instructor->id,
                    'semester' => 'First Semester 2026-2027',
                    'year_level' => 'Fourth Year',
                    'section' => $section,
                    'status' => 'active',
                    'join_code' => $joinCode,
                ]);
            }

            $studentNumber = 0;
            foreach (self::FIRST_NAMES as $firstName) {
                foreach (self::LAST_NAMES as $lastName) {
                    $courseIndex = intdiv($studentNumber, 40);
                    $section = self::COURSES[$courseIndex][2];
                    $email = $this->gmailAlias($owner, $firstName, $lastName);
                    $student = $this->account($email, $firstName, $lastName, 'student', $password, [
                        'year_level' => 'Fourth Year',
                        'section' => $section,
                        'student_id' => 'DEF26-'.str_pad((string) ($studentNumber + 1), 4, '0', STR_PAD_LEFT),
                    ]);

                    Enrollment::updateOrCreate([
                        'user_id' => $student->id,
                        'course_id' => $courses[$courseIndex]->id,
                    ], ['status' => 'active']);
                    $studentNumber++;
                }
            }
        });

        $this->command?->info('Created or updated 4 instructors, 160 students, 4 courses, and 160 active enrollments.');
    }

    private function account(
        string $email,
        string $firstName,
        string $lastName,
        string $role,
        string $password,
        array $profile,
    ): User {
        $user = User::firstOrNew(['email' => $email]);
        $isNew = ! $user->exists;
        $user->fill(array_merge($profile, [
            'first_name' => $firstName,
            'last_name' => $lastName,
            'role' => $role,
            'is_active' => true,
        ]));
        if ($isNew) {
            $user->password = $password;
            $user->forceFill(['email_verified_at' => now()]);
        }
        $user->save();

        return $user;
    }

    private function gmailAlias(string $owner, string $firstName, string $lastName, ?string $suffix = null): string
    {
        $parts = [Str::slug($firstName, '.'), Str::slug($lastName, '.')];
        if ($suffix !== null) {
            $parts[] = $suffix;
        }

        return $owner.'+'.implode('.', $parts).'@gmail.com';
    }
}
