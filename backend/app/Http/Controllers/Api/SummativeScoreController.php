<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\SummativeScore;
use App\Models\SummativeScoreLock;
use App\Models\User;
use App\Models\Schedule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SummativeScoreController extends Controller
{
    private function normalizeSubject(string $subject): string
    {
        return mb_strtolower(trim($subject));
    }

    private function canManageClassSubject(User $user, int $classId, string $subject): bool
    {
        if ($user->role === 'admin') {
            return true;
        }

        // Untuk fitur sumatif manual: guru boleh input/mapel tanpa wajib jadwal terpasang.
        return $user->role === 'guru';
    }

    private function calculate(array $sumatifItems): array
    {
        $normalizedItems = array_slice(array_pad($sumatifItems, 13, null), 0, 13);
        $validItems = array_values(array_filter($normalizedItems, fn ($v) => $v !== null));

        $nilaiSumatif = count($validItems) > 0
            ? round(array_sum($validItems) / count($validItems), 2)
            : 0.0;

        return [
            'sumatif_items' => $normalizedItems,
            'nilai_sumatif' => $nilaiSumatif,
        ];
    }

    private function calculateCombined(?float $nilaiTes, ?float $nilaiNonTes): ?float
    {
        $values = array_values(array_filter(
            [$nilaiTes, $nilaiNonTes],
            fn ($v) => $v !== null && is_finite($v)
        ));

        if (count($values) === 0) {
            return null;
        }

        return round(array_sum($values) / count($values), 2);
    }

    private function calculateRapor(float $nilaiSumatif, ?float $nilaiTes, ?float $nilaiNonTes): array
    {
        $nilaiGabungan = $this->calculateCombined($nilaiTes, $nilaiNonTes);
        $bobot70 = round($nilaiSumatif * 0.7, 2);
        $bobot30 = round(($nilaiGabungan ?? 0.0) * 0.3, 2);

        return [
            'nilai_gabungan' => $nilaiGabungan,
            'bobot_70' => $bobot70,
            'bobot_30' => $bobot30,
            'nilai_rapor' => round($bobot70 + $bobot30, 2),
        ];
    }

    private function getLock(int $classId, string $subject, string $academicYear, string $semester): ?SummativeScoreLock
    {
        return SummativeScoreLock::query()
            ->where('class_id', $classId)
            ->whereRaw('LOWER(subject) = ?', [$this->normalizeSubject($subject)])
            ->where('academic_year', $academicYear)
            ->where('semester', $semester)
            ->with('lockedByUser:id,name')
            ->first();
    }

    private function canEdit(User $user, ?SummativeScoreLock $lock): bool
    {
        if (!$lock) {
            return true;
        }

        return $user->role === 'admin';
    }

    public function subjects(Request $request)
    {
        $user = $request->user();

        $request->validate([
            'class_id' => 'required|integer|exists:classes,id',
        ]);

        $classId = (int) $request->input('class_id');

        $scheduleQuery = Schedule::query()->where('class_id', $classId);
        if ($user->role === 'guru') {
            $scheduleQuery->where('teacher_id', $user->id);
        }

        $scheduleSubjects = $scheduleQuery
            ->select('subject')
            ->distinct()
            ->orderBy('subject')
            ->pluck('subject');

        // Fallback dari data sumatif tersimpan jika jadwal belum lengkap/terhapus
        $savedQuery = SummativeScore::query()->where('class_id', $classId);
        if ($user->role === 'guru') {
            $savedQuery->where('teacher_id', $user->id);
        }

        $savedSubjects = $savedQuery
            ->select('subject')
            ->distinct()
            ->pluck('subject');

        $subjects = $scheduleSubjects
            ->merge($savedSubjects)
            ->filter(fn ($s) => is_string($s) && trim($s) !== '')
            ->unique(fn ($s) => mb_strtolower(trim((string) $s)))
            ->sort()
            ->values();

        return response()->json([
            'success' => true,
            'data' => $subjects,
        ]);
    }

    public function index(Request $request)
    {
        $user = $request->user();

        $request->validate([
            'class_id' => 'required|integer|exists:classes,id',
            'subject' => 'required|string|max:255',
            'academic_year' => 'required|string|max:50',
            'semester' => 'required|in:ganjil,genap',
        ]);

        $classId = (int) $request->input('class_id');
        $subject = trim((string) $request->input('subject'));
        $academicYear = trim((string) $request->input('academic_year'));
        $semester = (string) $request->input('semester');

        if (!$this->canManageClassSubject($user, $classId, $subject)) {
            return response()->json([
                'success' => false,
                'message' => 'Anda tidak punya akses ke kelas/mapel ini',
            ], 403);
        }

        $students = User::query()
            ->where('role', 'siswa')
            ->where('class_id', $classId)
            ->orderBy('name')
            ->get(['id', 'name', 'nisn']);

        $scores = SummativeScore::query()
            ->where('class_id', $classId)
            ->whereRaw('LOWER(subject) = ?', [$this->normalizeSubject($subject)])
            ->where('academic_year', $academicYear)
            ->where('semester', $semester)
            ->get()
            ->keyBy('student_id');

        $lock = $this->getLock($classId, $subject, $academicYear, $semester);
        $canEdit = $this->canEdit($user, $lock);
        $canLock = in_array($user->role, ['admin', 'guru'], true) && !$lock;
        $canUnlock = $user->role === 'admin' && (bool) $lock;

        $data = $students->map(function (User $student) use ($scores) {
            /** @var SummativeScore|null $score */
            $score = $scores->get($student->id);
            $nilaiSumatif = (float) ($score?->nilai_sumatif ?? 0);
            $nilaiTes = $score?->nilai_tes;
            $nilaiNonTes = $score?->nilai_non_tes;
            $rapor = $this->calculateRapor($nilaiSumatif, $nilaiTes, $nilaiNonTes);

            return [
                'student_id' => $student->id,
                'student_name' => $student->name,
                'student_nis' => $student->nisn ?? '',
                'sumatif_items' => $score?->sumatif_items ?? array_fill(0, 13, null),
                'nilai_sumatif' => $nilaiSumatif,
                'nilai_tes' => $nilaiTes,
                'nilai_non_tes' => $nilaiNonTes,
                'nilai_gabungan' => $rapor['nilai_gabungan'],
                'bobot_70' => $rapor['bobot_70'],
                'bobot_30' => $rapor['bobot_30'],
                'nilai_rapor' => $rapor['nilai_rapor'],
            ];
        })->values();

        return response()->json([
            'success' => true,
            'data' => $data,
            'meta' => [
                'lock' => [
                    'locked' => (bool) $lock,
                    'locked_at' => $lock?->locked_at?->toISOString(),
                    'locked_by' => $lock?->lockedByUser ? [
                        'id' => $lock->lockedByUser->id,
                        'name' => $lock->lockedByUser->name,
                    ] : null,
                    'can_edit' => $canEdit,
                    'can_lock' => $canLock,
                    'can_unlock' => $canUnlock,
                ],
            ],
        ]);
    }

    public function bulkUpsert(Request $request)
    {
        $user = $request->user();

        $request->validate([
            'class_id' => 'required|integer|exists:classes,id',
            'subject' => 'required|string|max:255',
            'academic_year' => 'required|string|max:50',
            'semester' => 'required|in:ganjil,genap',
            'scores' => 'required|array|min:1',
            'scores.*.student_id' => 'required|integer|exists:users,id',
            'scores.*.sumatif_items' => 'required|array|size:13',
            'scores.*.sumatif_items.*' => 'nullable|numeric|min:0|max:100',
            'scores.*.nilai_tes' => 'nullable|numeric|min:0|max:100',
            'scores.*.nilai_non_tes' => 'nullable|numeric|min:0|max:100',
        ]);

        $classId = (int) $request->input('class_id');
        $subject = trim((string) $request->input('subject'));
        $academicYear = trim((string) $request->input('academic_year'));
        $semester = (string) $request->input('semester');
        $scores = $request->input('scores', []);

        if (!$this->canManageClassSubject($user, $classId, $subject)) {
            return response()->json([
                'success' => false,
                'message' => 'Anda tidak punya akses ke kelas/mapel ini',
            ], 403);
        }

        $lock = $this->getLock($classId, $subject, $academicYear, $semester);
        if ($lock && $user->role !== 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'Nilai sumatif sudah difinalisasi dan dikunci. Hanya admin yang bisa mengubah.',
            ], 423);
        }

        $validStudentIds = User::query()
            ->where('role', 'siswa')
            ->where('class_id', $classId)
            ->pluck('id')
            ->all();
        $validStudentLookup = array_flip($validStudentIds);

        DB::transaction(function () use (
            $scores,
            $validStudentLookup,
            $classId,
            $user,
            $subject,
            $academicYear,
            $semester
        ) {
            foreach ($scores as $row) {
                $studentId = (int) $row['student_id'];
                if (!isset($validStudentLookup[$studentId])) {
                    continue;
                }

                $sumatifItems = array_map(
                    fn ($v) => $v === null || $v === '' ? null : (float) $v,
                    (array) ($row['sumatif_items'] ?? [])
                );

                $computed = $this->calculate($sumatifItems);
                $nilaiTes = isset($row['nilai_tes']) && $row['nilai_tes'] !== '' ? (float) $row['nilai_tes'] : null;
                $nilaiNonTes = isset($row['nilai_non_tes']) && $row['nilai_non_tes'] !== '' ? (float) $row['nilai_non_tes'] : null;
                $rapor = $this->calculateRapor($computed['nilai_sumatif'], $nilaiTes, $nilaiNonTes);

                SummativeScore::updateOrCreate(
                    [
                        'class_id' => $classId,
                        'student_id' => $studentId,
                        'subject' => $subject,
                        'academic_year' => $academicYear,
                        'semester' => $semester,
                    ],
                    [
                        'teacher_id' => $user->id,
                        'sumatif_items' => $computed['sumatif_items'],
                        'nilai_sumatif' => $computed['nilai_sumatif'],
                        'sumatif_akhir' => $computed['nilai_sumatif'],
                        'nilai_tes' => $nilaiTes,
                        'nilai_non_tes' => $nilaiNonTes,
                        'bobot_70' => $rapor['bobot_70'],
                        'bobot_30' => $rapor['bobot_30'],
                        'nilai_rapor' => $rapor['nilai_rapor'],
                    ]
                );
            }
        });

        return response()->json([
            'success' => true,
            'message' => 'Nilai sumatif berhasil disimpan',
        ]);
    }

    public function lock(Request $request)
    {
        $user = $request->user();

        $request->validate([
            'class_id' => 'required|integer|exists:classes,id',
            'subject' => 'required|string|max:255',
            'academic_year' => 'required|string|max:50',
            'semester' => 'required|in:ganjil,genap',
        ]);

        $classId = (int) $request->input('class_id');
        $subject = trim((string) $request->input('subject'));
        $academicYear = trim((string) $request->input('academic_year'));
        $semester = (string) $request->input('semester');

        if (!$this->canManageClassSubject($user, $classId, $subject)) {
            return response()->json([
                'success' => false,
                'message' => 'Anda tidak punya akses ke kelas/mapel ini',
            ], 403);
        }

        $existing = $this->getLock($classId, $subject, $academicYear, $semester);
        if ($existing) {
            return response()->json([
                'success' => false,
                'message' => 'Nilai sumatif sudah dalam keadaan terkunci',
            ], 422);
        }

        SummativeScoreLock::create([
            'class_id' => $classId,
            'subject' => $subject,
            'academic_year' => $academicYear,
            'semester' => $semester,
            'locked_by' => $user->id,
            'locked_at' => now(),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Nilai sumatif berhasil difinalisasi dan dikunci',
        ]);
    }

    public function unlock(Request $request)
    {
        $user = $request->user();

        if ($user->role !== 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'Hanya admin yang dapat membuka kunci nilai sumatif',
            ], 403);
        }

        $request->validate([
            'class_id' => 'required|integer|exists:classes,id',
            'subject' => 'required|string|max:255',
            'academic_year' => 'required|string|max:50',
            'semester' => 'required|in:ganjil,genap',
        ]);

        $classId = (int) $request->input('class_id');
        $subject = trim((string) $request->input('subject'));
        $academicYear = trim((string) $request->input('academic_year'));
        $semester = (string) $request->input('semester');

        $lock = $this->getLock($classId, $subject, $academicYear, $semester);
        if (!$lock) {
            return response()->json([
                'success' => false,
                'message' => 'Data belum dalam keadaan terkunci',
            ], 422);
        }

        $lock->delete();

        return response()->json([
            'success' => true,
            'message' => 'Kunci nilai sumatif berhasil dibuka',
        ]);
    }
}
