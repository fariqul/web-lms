<?php

namespace Tests\Feature;

use App\Models\Exam;
use App\Models\ExamResult;
use App\Models\Question;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ExamResultsExportFilterTest extends TestCase
{
    use RefreshDatabase;

    private function createClassRoom(string $name): int
    {
        return (int) DB::table('classes')->insertGetId([
            'name' => $name,
            'grade_level' => 'X',
            'academic_year' => '2026/2027',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createUser(string $role, int $classId, string $suffix): User
    {
        $id = (int) DB::table('users')->insertGetId([
            'name' => "User {$suffix}",
            'email' => "user-{$suffix}@example.com",
            'password' => Hash::make('password123'),
            'role' => $role,
            'class_id' => $classId,
            'nisn' => $role === 'siswa' ? "NISN{$suffix}" : null,
            'nip' => $role === 'guru' ? "NIP{$suffix}" : null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return User::query()->findOrFail($id);
    }

    private function createExam(int $teacherId, array $classIds): Exam
    {
        $exam = Exam::query()->create([
            'type' => 'ujian',
            'class_id' => $classIds[0],
            'teacher_id' => $teacherId,
            'title' => 'Export Filter Test',
            'description' => 'Export filter test',
            'subject' => 'Bahasa Inggris',
            'start_time' => now()->subHours(3),
            'end_time' => now()->subHour(),
            'duration' => 60,
            'status' => 'completed',
            'total_questions' => 1,
            'show_result' => true,
            'passing_score' => 70,
            'shuffle_questions' => false,
            'shuffle_options' => false,
            'max_violations' => 3,
        ]);

        $exam->classes()->sync($classIds);

        Question::query()->create([
            'exam_id' => $exam->id,
            'type' => 'multiple_choice',
            'question_text' => 'Soal export',
            'passage' => null,
            'image' => null,
            'options' => [
                ['text' => 'A', 'is_correct' => true],
                ['text' => 'B', 'is_correct' => false],
            ],
            'correct_answer' => 'A',
            'points' => 10,
            'order' => 1,
        ]);

        return $exam;
    }

    private function createCompletedResult(Exam $exam, int $studentId): void
    {
        ExamResult::query()->create([
            'exam_id' => $exam->id,
            'student_id' => $studentId,
            'status' => 'completed',
            'started_at' => now()->subHours(2),
            'finished_at' => now()->subHour(),
            'submitted_at' => now()->subHour(),
            'total_score' => 8,
            'max_score' => 10,
            'percentage' => 80,
            'violation_count' => 0,
        ]);
    }

    public function test_export_can_be_filtered_by_class(): void
    {
        $classA = $this->createClassRoom('X-Export-A');
        $classB = $this->createClassRoom('X-Export-B');
        $teacher = $this->createUser('guru', $classA, 'export-filter-teacher');
        $admin = $this->createUser('admin', $classA, 'export-filter-admin');
        $studentA = $this->createUser('siswa', $classA, 'export-filter-student-a');
        $studentB = $this->createUser('siswa', $classB, 'export-filter-student-b');
        $exam = $this->createExam($teacher->id, [$classA, $classB]);
        $this->createCompletedResult($exam, $studentA->id);
        $this->createCompletedResult($exam, $studentB->id);

        Sanctum::actingAs($admin);

        $response = $this->get("/api/export/exam-results/{$exam->id}?format=pdf&class_id={$classA}");

        $response->assertOk();
        $this->assertStringContainsString(
            'X-Export-A',
            (string) $response->headers->get('content-disposition')
        );
    }

    public function test_export_rejects_class_outside_exam_participants(): void
    {
        $classA = $this->createClassRoom('X-Export-In');
        $classC = $this->createClassRoom('X-Export-Out');
        $teacher = $this->createUser('guru', $classA, 'export-filter-teacher-out');
        $admin = $this->createUser('admin', $classA, 'export-filter-admin-out');
        $exam = $this->createExam($teacher->id, [$classA]);

        Sanctum::actingAs($admin);

        $this->getJson("/api/export/exam-results/{$exam->id}?format=pdf&class_id={$classC}")
            ->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Kelas yang dipilih tidak termasuk peserta ujian ini');
    }
}
