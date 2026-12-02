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

class ExamRepublishTest extends TestCase
{
    use RefreshDatabase;

    private function createClassRoom(string $name = 'X-Republish'): int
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

    private function createExam(int $teacherId, int $classId, string $status, $start, $end): Exam
    {
        $exam = Exam::query()->create([
            'type' => 'ujian',
            'class_id' => $classId,
            'teacher_id' => $teacherId,
            'title' => 'Ujian Republish',
            'description' => 'Republish test',
            'subject' => 'Bahasa Inggris',
            'start_time' => $start,
            'end_time' => $end,
            'duration' => 60,
            'status' => $status,
            'total_questions' => 1,
            'show_result' => true,
            'passing_score' => 70,
            'shuffle_questions' => false,
            'shuffle_options' => false,
            'max_violations' => 3,
        ]);

        $exam->classes()->sync([$classId]);

        Question::query()->create([
            'exam_id' => $exam->id,
            'type' => 'multiple_choice',
            'question_text' => 'Soal republish',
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

    private function createInProgressResult(Exam $exam, int $studentId): ExamResult
    {
        return ExamResult::query()->create([
            'exam_id' => $exam->id,
            'student_id' => $studentId,
            'status' => 'in_progress',
            'started_at' => now()->subMinutes(90),
            'total_score' => 0,
            'max_score' => 10,
            'percentage' => 0,
            'violation_count' => 0,
        ]);
    }

    public function test_republish_succeeds_for_finished_exam_with_abandoned_in_progress_attempt(): void
    {
        $classId = $this->createClassRoom('X-Republish-Ended');
        $teacher = $this->createUser('guru', $classId, 'republish-teacher-ended');
        $admin = $this->createUser('admin', $classId, 'republish-admin-ended');
        $student = $this->createUser('siswa', $classId, 'republish-student-ended');
        $exam = $this->createExam($teacher->id, $classId, 'scheduled', now()->subHours(3), now()->subHour());
        $result = $this->createInProgressResult($exam, $student->id);

        Sanctum::actingAs($admin);

        $this->postJson("/api/exams/{$exam->id}/republish", [
            'start_time' => now()->addDay()->toDateTimeString(),
            'duration_minutes' => 60,
            'class_ids' => [$classId],
            'reason' => 'Ujian ulang',
        ])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertSame('completed', $result->fresh()->status);
        $this->assertNotNull($result->fresh()->finished_at);

        $clone = Exam::query()
            ->where('title', 'Ujian Republish - Sesi Ulang 1')
            ->first();

        $this->assertNotNull($clone);
        $this->assertSame('scheduled', $clone->status);
    }

    public function test_republish_still_rejects_when_exam_window_is_not_over(): void
    {
        $classId = $this->createClassRoom('X-Republish-Running');
        $teacher = $this->createUser('guru', $classId, 'republish-teacher-running');
        $admin = $this->createUser('admin', $classId, 'republish-admin-running');
        $student = $this->createUser('siswa', $classId, 'republish-student-running');
        $exam = $this->createExam($teacher->id, $classId, 'active', now()->subMinutes(30), now()->addHour());
        $result = $this->createInProgressResult($exam, $student->id);

        Sanctum::actingAs($admin);

        $this->postJson("/api/exams/{$exam->id}/republish", [
            'start_time' => now()->addDay()->toDateTimeString(),
            'duration_minutes' => 60,
            'class_ids' => [$classId],
        ])
            ->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Re-publish hanya bisa untuk ujian yang sudah selesai');

        $this->assertSame('in_progress', $result->fresh()->status);
    }
}
