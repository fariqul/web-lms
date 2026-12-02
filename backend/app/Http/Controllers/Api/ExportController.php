<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Attendance;
use App\Models\AttendanceSession;
use App\Models\ClassRoom;
use App\Models\Exam;
use App\Models\ExamResult;
use App\Models\StudentEnrollment;
use App\Models\User;
use App\Support\NomorTes;
use Carbon\Carbon;
use App\Models\SystemSetting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\Font;
use Barryvdh\DomPDF\Facade\Pdf;

class ExportController extends Controller
{
    // =========================================
    // EXAM RESULTS (Template-based)
    // GET /api/export/exam-results/{examId}
    // =========================================
    public function examResults(Request $request, int $examId)
    {
        $user = $request->user();
        $isAdmin = $user?->role === 'admin';
        $isGuru  = $user?->role === 'guru';

        // Guru dapat download Excel hanya jika admin mengizinkan guru melihat hasil ujian
        if (!$isAdmin) {
            if (!$isGuru || SystemSetting::getTeacherExamResultsHidden()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Anda tidak memiliki akses untuk mengekspor hasil ujian. Hubungi admin untuk mengaktifkan visibilitas hasil ujian.',
                ], 403);
            }
        }

        $request->validate([
            'format' => 'required|in:xlsx,pdf',
            'class_id' => 'nullable|integer',
        ]);

        try {
            $format = $request->input('format');
            $exam = Exam::with(['classRoom', 'classes:id,name'])->findOrFail($examId);

            $examClassIds = $exam->classes->pluck('id')->map(fn ($id) => (int) $id)->all();
            if ($exam->class_id && !in_array((int) $exam->class_id, $examClassIds, true)) {
                $examClassIds[] = (int) $exam->class_id;
            }

            $filterClassId = $request->filled('class_id') ? (int) $request->input('class_id') : null;
            if ($filterClassId !== null && !in_array($filterClassId, $examClassIds, true)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Kelas yang dipilih tidak termasuk peserta ujian ini',
                ], 422);
            }

            $results = $exam->results()
                ->with(['student:id,name,nisn,nomor_tes,class_id', 'student.classRoom:id,name'])
                ->join('users', 'users.id', '=', 'exam_results.student_id')
                ->when($filterClassId !== null, fn ($query) => $query->where('users.class_id', $filterClassId))
                ->select('exam_results.*')
                ->get()
                ->sortBy(fn ($result) => NomorTes::sortKey($result->student?->nomor_tes, $result->student?->name))
                ->values();

            // Load answers per student (Answer doesn't have exam_result_id, uses exam_id + student_id)
            $allAnswers = \App\Models\Answer::where('exam_id', $exam->id)
                ->with('question:id,type,points')
                ->get()
                ->groupBy('student_id');

            // Attach answers to each result
            foreach ($results as $result) {
                $result->setRelation('studentAnswers', $allAnswers->get($result->student_id, collect()));
            }

            $className = $filterClassId !== null
                ? ($exam->classes->firstWhere('id', $filterClassId)->name ?? $exam->classRoom?->name ?? '-')
                : ($exam->classes->count() > 0
                    ? $exam->classes->pluck('name')->join(', ')
                    : ($exam->classRoom->name ?? '-'));

            // Count total MC questions for this exam
            $totalMcQuestions = $exam->questions()->where('type', '!=', 'essay')->count();

            // Get all students from the exported class(es) (including those who didn't take the exam)
            $classIds = $filterClassId !== null ? [$filterClassId] : $examClassIds;
            $allClassStudents = \App\Models\User::where('role', 'siswa')
                ->whereIn('class_id', $classIds)
                ->with('classRoom:id,name')
                ->get(['id', 'name', 'nisn', 'nomor_tes', 'class_id'])
                ->sortBy(fn ($student) => NomorTes::sortKey($student->nomor_tes, $student->name))
                ->values();

            $resultStudentIds = $results->pluck('student_id')->toArray();
            $missingStudents = $allClassStudents->filter(fn($s) => !in_array($s->id, $resultStudentIds));

            if ($format === 'xlsx') {
                return $this->generateExamResultsExcel($exam, $results, $className, $totalMcQuestions, $missingStudents, $filterClassId !== null ? $className : null);
            }

            return $this->generateExamResultsPdf($exam, $results, $className, $totalMcQuestions, $missingStudents, $filterClassId !== null ? $className : null);
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::error('[Export] examResults failed: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
            ]);
            return response()->json([
                'success' => false,
                'message' => 'Export gagal: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Generate exam results XLSX using template.
     */
    private function generateExamResultsExcel(Exam $exam, $results, string $className, int $totalMcQuestions = 0, $missingStudents = null, ?string $exportClass = null)
    {
        $templatePath = storage_path('app/templates/Template_Hasil_Ujian_LMS.xlsx');

        if (file_exists($templatePath)) {
            $spreadsheet = IOFactory::load($templatePath);
        } else {
            $spreadsheet = new Spreadsheet();
        }

        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Hasil Ujian');

        // Clear template data rows (rows 2-51)
        for ($r = 2; $r <= 51; $r++) {
            for ($c = 'A'; $c <= 'K'; $c++) {
                $sheet->setCellValue($c . $r, '');
            }
        }

        // --- Info header (rows 1-3) ---
        $sheet->mergeCells('A1:K1');
        $sheet->setCellValue('A1', 'Hasil Ujian: ' . $exam->title);
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $sheet->getStyle('A1')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

        $sheet->mergeCells('A2:K2');
        $sheet->setCellValue('A2', 'Mata Pelajaran: ' . ($exam->subject ?? '-') . '  |  Kelas: ' . $className . '  |  Tanggal: ' . ($exam->start_time ? $exam->start_time->format('d/m/Y') : '-'));
        $sheet->getStyle('A2')->getFont()->setSize(11)->setItalic(true);
        $sheet->getStyle('A2')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

        $sheet->mergeCells('A3:K3');
        $sheet->setCellValue('A3', 'Diekspor: ' . now()->format('d/m/Y H:i'));
        $sheet->getStyle('A3')->getFont()->setSize(9)->setColor(new \PhpOffice\PhpSpreadsheet\Style\Color('FF666666'));
        $sheet->getStyle('A3')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

        // --- Column headers (row 4) ---
        $headerRow = 4;
        $headers = ['No', 'No. Tes', 'Nama Siswa', 'NIS', 'Kelas', 'Pilihan Ganda', 'Nilai Essay', 'Nilai Total', 'Status', 'Waktu Selesai', 'Keterangan'];
        $cols = range('A', 'K');

        foreach ($headers as $idx => $header) {
            $cell = $cols[$idx] . $headerRow;
            $sheet->setCellValue($cell, $header);
        }

        // Header styling - blue fill
        $headerStyle = [
            'font' => ['bold' => true, 'color' => ['rgb' => '000000'], 'size' => 11],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'D9E1F2']],
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN]],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
        ];
        $sheet->getStyle("A{$headerRow}:K{$headerRow}")->applyFromArray($headerStyle);

        // --- Data rows ---
        $dataRow = $headerRow + 1;
        $totalScore = 0;
        $passCount = 0;

        foreach ($results as $i => $result) {
            $row = $dataRow + $i;

            // Count correct/wrong from answers and essay scores
            $correct = 0;
            $wrong = 0;
            $hasEssay = false;
            $ungradedEssay = 0;
            $essayScore = 0;
            $essayMaxScore = 0;

            if ($result->studentAnswers) {
                foreach ($result->studentAnswers as $answer) {
                    $qType = $answer->question->type ?? 'multiple_choice';
                    if ($qType === 'essay') {
                        $hasEssay = true;
                        $essayMaxScore += ($answer->question->points ?? 0);
                        if ($answer->score === null) {
                            $ungradedEssay++;
                        } else {
                            $essayScore += $answer->score;
                        }
                    } else {
                        if ($answer->is_correct) {
                            $correct++;
                        } else {
                            $wrong++;
                        }
                    }
                }
            }

            $pct = $result->max_score > 0 ? round(($result->total_score / $result->max_score) * 100, 2) : 0;
            $passingScore = $exam->passing_score ?? 75;
            $status = $pct >= $passingScore ? 'Lulus' : 'Tidak Lulus';
            $finishedAt = $result->finished_at ? \Carbon\Carbon::parse($result->finished_at)->format('H:i:s') : '-';

            // Keterangan
            $keterangan = '';

            // Nilai essay display
            $nilaiEssay = '-';
            if ($hasEssay) {
                $nilaiEssay = $essayScore . '/' . $essayMaxScore;
            }

            $sheet->setCellValue('A' . $row, $i + 1);
            $sheet->setCellValue('B' . $row, $result->student->nomor_tes ?? '-');
            $sheet->setCellValue('C' . $row, $result->student->name ?? '-');
            $sheet->setCellValue('D' . $row, $result->student->nisn ?? '-');
            $sheet->setCellValue('E' . $row, $result->student->classRoom->name ?? '-');
            $sheet->setCellValue('F' . $row, $correct . '/' . $totalMcQuestions);
            $sheet->setCellValue('G' . $row, $nilaiEssay);
            $sheet->setCellValue('H' . $row, $result->total_score . '/' . ($result->max_score ?? 100));
            $sheet->setCellValue('I' . $row, $status);
            $sheet->setCellValue('J' . $row, $finishedAt);
            $sheet->setCellValue('K' . $row, $keterangan);

            // Status color
            $statusColor = $status === 'Lulus' ? '27AE60' : 'E74C3C';
            $sheet->getStyle('I' . $row)->getFont()->setColor(new \PhpOffice\PhpSpreadsheet\Style\Color('FF' . $statusColor));
            $sheet->getStyle('I' . $row)->getFont()->setBold(true);

            // Alternating row color
            if ($i % 2 === 1) {
                $sheet->getStyle("A{$row}:K{$row}")->getFill()
                    ->setFillType(Fill::FILL_SOLID)
                    ->getStartColor()->setRGB('F2F2F2');
            }

            $totalScore += $pct;
            if ($status === 'Lulus') $passCount++;
        }

        // Add rows for students who didn't take the exam
        $missingCount = 0;
        if ($missingStudents && $missingStudents->count() > 0) {
            $missingCount = $missingStudents->count();
            foreach ($missingStudents->values() as $j => $student) {
                $row = $dataRow + count($results) + $j;
                $idx = count($results) + $j;
                $sheet->setCellValue('A' . $row, $idx + 1);
                $sheet->setCellValue('B' . $row, $student->nomor_tes ?? '-');
                $sheet->setCellValue('C' . $row, $student->name ?? '-');
                $sheet->setCellValue('D' . $row, $student->nisn ?? '-');
                $sheet->setCellValue('E' . $row, $student->classRoom->name ?? '-');
                $sheet->setCellValue('F' . $row, '-');
                $sheet->setCellValue('G' . $row, '-');
                $sheet->setCellValue('H' . $row, '-');
                $sheet->setCellValue('I' . $row, 'Tidak Mengerjakan');
                $sheet->setCellValue('J' . $row, '-');
                $sheet->setCellValue('K' . $row, '');

                // Status color - orange for not attempted
                $sheet->getStyle('I' . $row)->getFont()->setColor(new \PhpOffice\PhpSpreadsheet\Style\Color('FFFF8C00'));
                $sheet->getStyle('I' . $row)->getFont()->setBold(true);

                if ($idx % 2 === 1) {
                    $sheet->getStyle("A{$row}:K{$row}")->getFill()
                        ->setFillType(Fill::FILL_SOLID)
                        ->getStartColor()->setRGB('F2F2F2');
                }
            }
        }

        $totalRows = count($results) + $missingCount;
        $lastDataRow = $dataRow + $totalRows - 1;

        // Data borders
        if (count($results) > 0) {
            $sheet->getStyle("A{$dataRow}:K{$lastDataRow}")->applyFromArray([
                'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN]],
                'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
            ]);
            // Center columns
            $sheet->getStyle("A{$dataRow}:A{$lastDataRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("B{$dataRow}:B{$lastDataRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("E{$dataRow}:E{$lastDataRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("F{$dataRow}:H{$lastDataRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("J{$dataRow}:J{$lastDataRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        }

        // --- Summary section ---
        $summaryRow = $lastDataRow + 2;
        $tookExamCount = count($results);
        $count = $totalRows;
        $avgScore = $tookExamCount > 0 ? round($totalScore / $tookExamCount, 2) : 0;
        $failCount = $tookExamCount - $passCount;

        $summaryData = [
            ['Total Siswa', $count],
            ['Mengerjakan', $tookExamCount],
            ['Tidak Mengerjakan', $missingCount],
            ['Rata-rata Nilai', $avgScore],
            ['Lulus', $passCount],
            ['Tidak Lulus', $failCount],
            ['Persentase Kelulusan', $count > 0 ? round(($passCount / $count) * 100, 1) . '%' : '0%'],
        ];

        $sheet->setCellValue('A' . $summaryRow, 'RINGKASAN');
        $sheet->getStyle('A' . $summaryRow)->getFont()->setBold(true)->setSize(11);
        $summaryRow++;

        foreach ($summaryData as $item) {
            $sheet->setCellValue('A' . $summaryRow, $item[0]);
            $sheet->setCellValue('B' . $summaryRow, $item[1]);
            $sheet->getStyle('A' . $summaryRow)->getFont()->setBold(true);
            $summaryRow++;
        }

        // Column widths
        $widths = ['A' => 5, 'B' => 12, 'C' => 25, 'D' => 15, 'E' => 10, 'F' => 14, 'G' => 14, 'H' => 14, 'I' => 12, 'J' => 14, 'K' => 25];
        foreach ($widths as $col => $w) {
            $sheet->getColumnDimension($col)->setWidth($w);
        }

        // Write to temp file and return
        $filename = 'Hasil_Ujian_' . str_replace(' ', '_', $this->sanitizeFilename($exam->title))
            . ($exportClass ? '_' . str_replace(' ', '_', $this->sanitizeFilename($exportClass)) : '')
            . '_' . date('Y-m-d');
        $tempFile = tempnam(sys_get_temp_dir(), 'xlsx_');
        $writer = new Xlsx($spreadsheet);
        $writer->save($tempFile);

        return response()->download($tempFile, $filename . '.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend(true);
    }

    /**
     * Generate exam results PDF with DomPDF.
     */
    private function generateExamResultsPdf(Exam $exam, $results, string $className, int $totalMcQuestions = 0, $missingStudents = null, ?string $exportClass = null)
    {
        $rows = [];
        foreach ($results as $i => $result) {
            $correct = 0;
            $wrong = 0;
            $essayScore = 0;
            $essayMaxScore = 0;
            $hasEssay = false;

            if ($result->studentAnswers) {
                foreach ($result->studentAnswers as $answer) {
                    $qType = $answer->question->type ?? 'multiple_choice';
                    if ($qType === 'essay') {
                        $hasEssay = true;
                        $essayMaxScore += ($answer->question->points ?? 0);
                        if ($answer->score !== null) {
                            $essayScore += $answer->score;
                        }
                    } else {
                        if ($answer->is_correct) $correct++;
                        else $wrong++;
                    }
                }
            }

            $pct = $result->max_score > 0 ? round(($result->total_score / $result->max_score) * 100, 2) : 0;
            $passingScore = $exam->passing_score ?? 75;
            $status = $pct >= $passingScore ? 'Lulus' : 'Tidak Lulus';
            $finishedAt = $result->finished_at ? \Carbon\Carbon::parse($result->finished_at)->format('H:i:s') : '-';

            $rows[] = [
                'no' => $i + 1,
                'nomor_tes' => $result->student->nomor_tes ?? '-',
                'name' => $result->student->name ?? '-',
                'nisn' => $result->student->nisn ?? '-',
                'kelas' => $result->student->classRoom->name ?? '-',
                'jawaban' => $correct . '/' . $totalMcQuestions,
                'essay' => $hasEssay ? $essayScore . '/' . $essayMaxScore : '-',
                'skor' => $result->total_score . '/' . ($result->max_score ?? 100),
                'pct' => $pct,
                'status' => $status,
                'time' => $finishedAt,
            ];
        }

        // Add missing students who didn't take the exam
        $missingCount = 0;
        if ($missingStudents && $missingStudents->count() > 0) {
            $missingCount = $missingStudents->count();
            $startNo = count($rows) + 1;
            foreach ($missingStudents->values() as $j => $student) {
                $rows[] = [
                    'no' => $startNo + $j,
                    'nomor_tes' => $student->nomor_tes ?? '-',
                    'name' => $student->name ?? '-',
                    'nisn' => $student->nisn ?? '-',
                    'kelas' => $student->classRoom->name ?? '-',
                    'jawaban' => '-',
                    'essay' => '-',
                    'skor' => '-',
                    'pct' => 0,
                    'status' => 'Tidak Mengerjakan',
                    'time' => '-',
                ];
            }
        }

        $totalCount = count($rows);
        $tookExamRows = collect($rows)->where('status', '!=', 'Tidak Mengerjakan');
        $avgScore = $tookExamRows->count() > 0 ? round($tookExamRows->avg('pct'), 2) : 0;
        $passCount = $tookExamRows->where('status', 'Lulus')->count();

        $html = $this->examResultsPdfHtml($exam, $className, $rows, $totalCount, $avgScore, $passCount, $missingCount);

        $pdf = Pdf::loadHTML($html)->setPaper('a4', 'landscape');
        $filename = 'Hasil_Ujian_' . str_replace(' ', '_', $this->sanitizeFilename($exam->title))
            . ($exportClass ? '_' . str_replace(' ', '_', $this->sanitizeFilename($exportClass)) : '')
            . '_' . date('Y-m-d') . '.pdf';

        return $pdf->download($filename);
    }

    private function examResultsPdfHtml(Exam $exam, string $className, array $rows, int $total, float $avg, int $pass, int $missingCount = 0): string
    {
        $date = $exam->start_time ? $exam->start_time->format('d/m/Y') : '-';
        $exportDate = now()->format('d/m/Y H:i');
        $failCount = $total - $pass - $missingCount;
        $passPct = $total > 0 ? round(($pass / $total) * 100, 1) : 0;

        $html = '<!DOCTYPE html><html><head><meta charset="UTF-8">';
        $html .= '<style>';
        $html .= 'body{font-family:Arial,sans-serif;font-size:11px;margin:15px 20px;color:#222}';
        $html .= 'h1{font-size:16px;text-align:center;margin:0 0 4px}';
        $html .= '.subtitle{text-align:center;font-size:11px;color:#555;margin-bottom:2px}';
        $html .= '.meta{text-align:center;font-size:9px;color:#888;margin-bottom:12px}';
        $html .= 'table{width:100%;border-collapse:collapse;margin-bottom:12px}';
        $html .= 'th,td{border:1px solid #444;padding:5px 7px}';
        $html .= 'th{background:#2563eb;color:#fff;font-weight:bold;text-align:center;font-size:10px}';
        $html .= 'td{font-size:10px}';
        $html .= 'tr:nth-child(even){background:#f3f4f6}';
        $html .= '.center{text-align:center}';
        $html .= '.lulus{color:#27ae60;font-weight:bold}';
        $html .= '.tidak{color:#e74c3c;font-weight:bold}';
        $html .= '.belum{color:#ff8c00;font-weight:bold}';
        $html .= '.summary{margin-top:8px}';
        $html .= '.summary td{border:none;padding:3px 8px;font-size:11px}';
        $html .= '.summary .label{font-weight:bold;width:180px}';
        $html .= '.footer{text-align:center;margin-top:15px;font-size:9px;color:#aaa}';
        $html .= '</style></head><body>';

        $html .= '<h1>' . htmlspecialchars('Hasil Ujian: ' . $exam->title) . '</h1>';
        $html .= '<div class="subtitle">Mata Pelajaran: ' . htmlspecialchars($exam->subject ?? '-') . ' | Kelas: ' . htmlspecialchars($className) . ' | Tanggal: ' . $date . '</div>';
        $html .= '<div class="meta">Diekspor: ' . $exportDate . '</div>';

        $html .= '<table><thead><tr>';
        foreach (['No', 'No. Tes', 'Nama Siswa', 'NIS', 'Kelas', 'Pilihan Ganda', 'Nilai Essay', 'Nilai Total', 'Status', 'Waktu'] as $h) {
            $html .= '<th>' . $h . '</th>';
        }
        $html .= '</tr></thead><tbody>';

        foreach ($rows as $r) {
            $cls = $r['status'] === 'Lulus' ? 'lulus' : ($r['status'] === 'Tidak Mengerjakan' ? 'belum' : 'tidak');
            $html .= '<tr>';
            $html .= '<td class="center">' . $r['no'] . '</td>';
            $html .= '<td class="center">' . htmlspecialchars($r['nomor_tes']) . '</td>';
            $html .= '<td>' . htmlspecialchars($r['name']) . '</td>';
            $html .= '<td class="center">' . htmlspecialchars($r['nisn']) . '</td>';
            $html .= '<td class="center">' . htmlspecialchars($r['kelas']) . '</td>';
            $html .= '<td class="center">' . $r['jawaban'] . '</td>';
            $html .= '<td class="center">' . $r['essay'] . '</td>';
            $html .= '<td class="center">' . $r['skor'] . '</td>';
            $html .= '<td class="center ' . $cls . '">' . $r['status'] . '</td>';
            $html .= '<td class="center">' . $r['time'] . '</td>';
            $html .= '</tr>';
        }

        $html .= '</tbody></table>';

        $html .= '<table class="summary">';
        $html .= '<tr><td class="label">Total Siswa:</td><td>' . $total . '</td></tr>';
        $html .= '<tr><td class="label">Mengerjakan:</td><td>' . ($total - $missingCount) . '</td></tr>';
        $html .= '<tr><td class="label">Tidak Mengerjakan:</td><td>' . $missingCount . '</td></tr>';
        $html .= '<tr><td class="label">Rata-rata Nilai:</td><td>' . $avg . '</td></tr>';
        $html .= '<tr><td class="label">Lulus:</td><td>' . $pass . '</td></tr>';
        $html .= '<tr><td class="label">Tidak Lulus:</td><td>' . $failCount . '</td></tr>';
        $html .= '<tr><td class="label">Persentase Kelulusan:</td><td>' . $passPct . '%</td></tr>';
        $html .= '</table>';

        $html .= '<div class="footer">SMA 15 Makassar LMS - Diekspor pada ' . $exportDate . '</div>';
        $html .= '</body></html>';

        return $html;
    }

    // =========================================
    // GRADES (Generic)
    // GET /api/export/grades
    // =========================================
    public function grades(Request $request)
    {
        $request->validate([
            'format' => 'required|in:xlsx,pdf',
            'class_id' => 'nullable|integer|exists:classes,id',
            'exam_id' => 'nullable|integer|exists:exams,id',
        ]);

        $format = $request->input('format');

        // If specific exam requested, redirect to examResults
        if ($request->exam_id) {
            return $this->examResults($request, $request->exam_id);
        }

        // All grades for a class
        $classId = $request->class_id;
        $class = $classId ? ClassRoom::findOrFail($classId) : null;

        $query = ExamResult::with(['student:id,name,nisn', 'exam:id,title,subject,class_id'])
            ->orderBy('exam_id')
            ->orderByDesc('total_score');

        if ($classId) {
            $query->whereHas('exam', function ($q) use ($classId) {
                $q->where('class_id', $classId)
                  ->orWhereHas('classes', fn($cq) => $cq->where('classes.id', $classId));
            });
        }

        $results = $query->get();

        $data = [
            'title' => 'Rekap Nilai' . ($class ? ' - ' . $class->name : ''),
            'headers' => ['No', 'Nama', 'NISN', 'Ujian', 'Mata Pelajaran', 'Skor', 'Maks', 'Persentase'],
            'rows' => [],
        ];

        foreach ($results as $i => $result) {
            $pct = $result->max_score > 0 ? round(($result->total_score / $result->max_score) * 100, 2) : 0;
            $data['rows'][] = [
                $i + 1,
                $result->student->name ?? '-',
                $result->student->nisn ?? '-',
                $result->exam->title ?? '-',
                $result->exam->subject ?? '-',
                $result->total_score,
                $result->max_score,
                $pct . '%',
            ];
        }

        return $this->generateExport($data, $format, 'nilai');
    }

    // =========================================
    // ATTENDANCE
    // GET /api/export/attendance
    // =========================================
    public function attendance(Request $request)
    {
        $request->validate([
            'format' => 'required|in:xlsx,pdf',
            'class_id' => 'nullable|integer|exists:classes,id',
            'period' => 'nullable|in:week,month,semester',
            'week' => 'nullable|integer|min:1|max:53|required_if:period,week',
            'month' => 'nullable|integer|min:1|max:12|required_if:period,month',
            'year' => 'nullable|integer|min:2020|max:2099|required_if:period,month,week',
            'semester' => 'nullable|integer|in:1,2|required_if:period,semester',
            'academic_year' => 'nullable|string|required_if:period,semester',
        ]);

        if ($request->user()?->role !== 'admin') {
            // Guru bisa export, tapi scope dibatasi ke sesi miliknya sendiri (filter by teacher_id diterapkan di query bawah)
            // Admin bisa export semua kelas tanpa batasan
            $isAdmin = false;
        } else {
            $isAdmin = true;
        }

        $format = $request->input('format');
        $classId = $request->input('class_id');
        $period = $request->input('period', 'month');

        $class = $classId ? ClassRoom::findOrFail($classId) : null;

        $periodLabel = '';
        if ($period === 'week') {
            $week = (int) $request->input('week');
            $year = (int) $request->input('year', now()->year);
            $startDate = Carbon::now()->setISODate($year, $week)->startOfWeek();
            $endDate = (clone $startDate)->endOfWeek();
            $periodLabel = 'Minggu ' . $week . ' ' . $year;
        } elseif ($period === 'semester') {
            $semester = (int) $request->input('semester');
            $academicYear = $request->input('academic_year');
            [$startYear, $endYear] = $this->parseAcademicYear($academicYear);

            if (!$startYear || !$endYear) {
                return response()->json([
                    'success' => false,
                    'message' => 'Tahun akademik tidak valid',
                ], 422);
            }

            if ($semester === 1) {
                $startDate = Carbon::create($startYear, 7, 1)->startOfDay();
                $endDate = Carbon::create($startYear, 12, 31)->endOfDay();
                $semesterLabel = 'Ganjil';
            } else {
                $startDate = Carbon::create($endYear, 1, 1)->startOfDay();
                $endDate = Carbon::create($endYear, 6, 30)->endOfDay();
                $semesterLabel = 'Genap';
            }

            $periodLabel = 'Semester ' . $semesterLabel . ' ' . $academicYear;
        } else {
            $month = (int) $request->input('month', now()->month);
            $year = (int) $request->input('year', now()->year);
            $startDate = Carbon::create($year, $month, 1)->startOfMonth();
            $endDate = (clone $startDate)->endOfMonth();
            $periodLabel = $this->monthName($month) . ' ' . $year;
        }

        $sessionsQuery = AttendanceSession::with(['teacher:id,name', 'class:id,name'])
            ->whereBetween('valid_from', [$startDate, $endDate]);

        if ($classId) {
            $sessionsQuery->where('class_id', $classId);
        }

        // Guru hanya bisa export sesi miliknya sendiri
        if (!$isAdmin) {
            $sessionsQuery->where('teacher_id', $request->user()->id);
        }

        $sessions = $sessionsQuery->get(['id', 'class_id', 'teacher_id', 'subject', 'valid_from']);
        $sessionIds = $sessions->pluck('id');
        $attendanceBySession = Attendance::whereIn('session_id', $sessionIds)
            ->get(['session_id', 'student_id', 'status'])
            ->groupBy('session_id');

        $groups = $sessions->groupBy(function ($session) {
            return $session->teacher_id . '|' . ($session->subject ?? '-') . '|' . $session->class_id;
        })->map(function ($items) {
            $first = $items->first();
            return [
                'teacher_name' => $first->teacher?->name ?? 'Tidak diketahui',
                'subject' => $first->subject ?? 'Tanpa Mapel',
                'class_name' => $first->class?->name ?? '-',
                'class_id' => $first->class_id,
                'sessions' => $items,
            ];
        })->values()->sortBy(function ($group) {
            return strtolower($group['teacher_name'] . '|' . $group['subject'] . '|' . $group['class_name']);
        })->values();

        $studentsByClass = [];
        $rows = [];
        $rowNumber = 1;

        foreach ($groups as $group) {
            $classIdForGroup = $group['class_id'];
            if (!isset($studentsByClass[$classIdForGroup])) {
                $studentsByClass[$classIdForGroup] = User::where('role', 'siswa')
                    ->whereHas('enrollments', function ($query) use ($classIdForGroup, $startDate, $endDate) {
                        $query->where('class_id', $classIdForGroup)
                            ->whereDate('start_date', '<=', $endDate)
                            ->where(function ($sub) use ($startDate) {
                                $sub->whereNull('end_date')
                                    ->orWhereDate('end_date', '>=', $startDate);
                            });
                    })
                    ->orderBy('name')
                    ->get(['id', 'name', 'nisn', 'nis']);
            }

            $counts = [];
            foreach ($group['sessions'] as $session) {
                $sessionAttendances = $attendanceBySession->get($session->id, collect());
                foreach ($sessionAttendances as $attendance) {
                    $studentId = $attendance->student_id;
                    if (!isset($counts[$studentId])) {
                        $counts[$studentId] = ['hadir' => 0, 'sakit' => 0, 'izin' => 0, 'alpha' => 0];
                    }
                    if (isset($counts[$studentId][$attendance->status])) {
                        $counts[$studentId][$attendance->status]++;
                    }
                }
            }

            foreach ($studentsByClass[$classIdForGroup] as $student) {
                $studentCounts = $counts[$student->id] ?? ['hadir' => 0, 'sakit' => 0, 'izin' => 0, 'alpha' => 0];
                $total = array_sum($studentCounts);
                $percentage = $total > 0 ? round(($studentCounts['hadir'] / $total) * 100, 2) : 0;

                $rows[] = [
                    $rowNumber++,
                    $group['teacher_name'],
                    $group['subject'],
                    $group['class_name'],
                    $student->nisn ?? '-',
                    $student->nis ?? '-',
                    $student->name,
                    $studentCounts['hadir'],
                    $studentCounts['izin'],
                    $studentCounts['sakit'],
                    $studentCounts['alpha'],
                    $total,
                ];
            }
        }

        $subtitleParts = ['Periode: ' . $periodLabel];
        if ($class) {
            array_unshift($subtitleParts, 'Kelas: ' . $class->name);
        }

        $data = [
            'title' => 'Rekap Absensi',
            'subtitle' => implode(' | ', $subtitleParts),
            'headers' => ['No', 'Guru', 'Mata Pelajaran', 'Kelas', 'NISN', 'NIS', 'Nama', 'Hadir', 'Izin', 'Sakit', 'Alpha', 'Total'],
            'rows' => $rows,
        ];

        return $this->generateExport($data, $format, 'absensi');
    }

    private function parseAcademicYear(?string $academicYear): array
    {
        if (!$academicYear) {
            return [null, null];
        }

        if (preg_match('/(\d{4})\D+(\d{4})/', $academicYear, $matches)) {
            return [(int) $matches[1], (int) $matches[2]];
        }

        if (preg_match('/\d{4}/', $academicYear, $matches)) {
            $startYear = (int) $matches[0];
            return [$startYear, $startYear + 1];
        }

        return [null, null];
    }

    // =========================================
    // STUDENT REPORT (Rapor)
    // GET /api/export/student/{studentId}
    // =========================================
    public function studentReport(Request $request, int $studentId)
    {
        $request->validate([
            'format' => 'required|in:xlsx,pdf',
            'semester' => 'nullable|string',
        ]);

        $format = $request->input('format');
        $student = User::with('classRoom')->findOrFail($studentId);

        $examResults = ExamResult::where('student_id', $studentId)
            ->with(['exam:id,title,subject'])
            ->get();

        $subjectScores = [];
        foreach ($examResults as $result) {
            $subject = $result->exam->subject ?? 'Lainnya';
            if (!isset($subjectScores[$subject])) {
                $subjectScores[$subject] = ['total' => 0, 'count' => 0];
            }
            $pct = $result->max_score > 0 ? round(($result->total_score / $result->max_score) * 100, 2) : 0;
            $subjectScores[$subject]['total'] += $pct;
            $subjectScores[$subject]['count']++;
        }

        $totalAttendance = Attendance::where('student_id', $studentId)->count();
        $presentCount = Attendance::where('student_id', $studentId)->where('status', 'hadir')->count();
        $attendancePct = $totalAttendance > 0 ? round(($presentCount / $totalAttendance) * 100, 2) : 0;

        $data = [
            'title' => 'Rapor Siswa: ' . $student->name,
            'subtitle' => 'Kelas: ' . ($student->classRoom->name ?? '-') . ' | NISN: ' . ($student->nisn ?? '-'),
            'headers' => ['No', 'Mata Pelajaran', 'Jumlah Ujian', 'Rata-rata Nilai'],
            'rows' => [],
        ];

        $no = 1;
        $overallTotal = 0;
        $overallCount = 0;
        foreach ($subjectScores as $subject => $scores) {
            $avg = $scores['count'] > 0 ? round($scores['total'] / $scores['count'], 2) : 0;
            $data['rows'][] = [$no++, $subject, $scores['count'], $avg];
            $overallTotal += $avg;
            $overallCount++;
        }

        $data['summary'] = [
            'Rata-rata Keseluruhan' => $overallCount > 0 ? round($overallTotal / $overallCount, 2) : 0,
            'Persentase Kehadiran' => $attendancePct . '%',
            'Total Kehadiran' => $presentCount . '/' . $totalAttendance,
        ];

        return $this->generateExport($data, $format, 'rapor_' . $student->name);
    }

    // =========================================
    // GENERIC EXPORT (PhpSpreadsheet + DomPDF)
    // =========================================
    private function sanitizeFilename(string $name): string
    {
        // Content-Disposition rejects "/" and "\" (Symfony HeaderUtils); exam titles may contain them.
        return str_replace(['/', '\\', ':', '*', '?', '"', '<', '>', '|'], '-', $name);
    }

    private function generateExport(array $data, string $format, string $filenameBase)
    {
        $filename = str_replace(' ', '_', $this->sanitizeFilename($filenameBase)) . '_' . date('Y-m-d');

        if ($format === 'xlsx') {
            return $this->generateXlsx($data, $filename);
        }

        return $this->generatePdf($data, $filename);
    }

    /**
     * Generate real XLSX with PhpSpreadsheet.
     */
    private function generateXlsx(array $data, string $filename)
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Data');

        $row = 1;

        // Title
        $lastCol = chr(64 + count($data['headers'])); // e.g. 'H' for 8 columns
        $sheet->mergeCells("A{$row}:{$lastCol}{$row}");
        $sheet->setCellValue("A{$row}", $data['title'] ?? '');
        $sheet->getStyle("A{$row}")->getFont()->setBold(true)->setSize(14);
        $sheet->getStyle("A{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $row++;

        if (!empty($data['subtitle'])) {
            $sheet->mergeCells("A{$row}:{$lastCol}{$row}");
            $sheet->setCellValue("A{$row}", $data['subtitle']);
            $sheet->getStyle("A{$row}")->getFont()->setSize(11)->setItalic(true);
            $sheet->getStyle("A{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $row++;
        }

        // Export date
        $sheet->mergeCells("A{$row}:{$lastCol}{$row}");
        $sheet->setCellValue("A{$row}", 'Diekspor: ' . now()->format('d/m/Y H:i'));
        $sheet->getStyle("A{$row}")->getFont()->setSize(9)->setColor(new \PhpOffice\PhpSpreadsheet\Style\Color('FF888888'));
        $sheet->getStyle("A{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $row++;

        // Blank row
        $row++;

        // Headers
        $headerRow = $row;
        foreach ($data['headers'] as $idx => $header) {
            $col = chr(65 + $idx);
            $sheet->setCellValue($col . $headerRow, $header);
        }
        $sheet->getStyle("A{$headerRow}:{$lastCol}{$headerRow}")->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => '000000'], 'size' => 11],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'D9E1F2']],
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN]],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
        ]);
        $row++;

        // Data rows
        $dataStart = $row;
        foreach ($data['rows'] as $idx => $rowData) {
            foreach ($rowData as $colIdx => $value) {
                $col = chr(65 + $colIdx);
                $sheet->setCellValue($col . $row, $value);
            }
            // Alternating color
            if ($idx % 2 === 1) {
                $sheet->getStyle("A{$row}:{$lastCol}{$row}")->getFill()
                    ->setFillType(Fill::FILL_SOLID)
                    ->getStartColor()->setRGB('F2F2F2');
            }
            $row++;
        }

        // Data borders
        if (count($data['rows']) > 0) {
            $lastDataRow = $row - 1;
            $sheet->getStyle("A{$dataStart}:{$lastCol}{$lastDataRow}")->applyFromArray([
                'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN]],
            ]);
        }

        // Summary
        if (!empty($data['summary'])) {
            $row++;
            foreach ($data['summary'] as $label => $value) {
                $sheet->setCellValue('A' . $row, $label);
                $sheet->setCellValue('B' . $row, $value);
                $sheet->getStyle('A' . $row)->getFont()->setBold(true);
                $row++;
            }
        }

        // Auto-size columns
        foreach (range('A', $lastCol) as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }

        $tempFile = tempnam(sys_get_temp_dir(), 'xlsx_');
        $writer = new Xlsx($spreadsheet);
        $writer->save($tempFile);

        return response()->download($tempFile, $filename . '.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend(true);
    }

    /**
     * Generate real PDF with DomPDF.
     */
    private function generatePdf(array $data, string $filename)
    {
        $exportDate = now()->format('d/m/Y H:i');

        $html = '<!DOCTYPE html><html><head><meta charset="UTF-8"><style>';
        $html .= 'body{font-family:Arial,sans-serif;font-size:11px;margin:15px 20px;color:#222}';
        $html .= 'h1{font-size:16px;text-align:center;margin:0 0 4px}';
        $html .= '.subtitle{text-align:center;font-size:11px;color:#555;margin-bottom:2px}';
        $html .= '.meta{text-align:center;font-size:9px;color:#888;margin-bottom:12px}';
        $html .= 'table{width:100%;border-collapse:collapse;margin-bottom:12px}';
        $html .= 'th,td{border:1px solid #444;padding:5px 7px;font-size:10px}';
        $html .= 'th{background:#2563eb;color:#fff;font-weight:bold;text-align:center}';
        $html .= 'tr:nth-child(even){background:#f3f4f6}';
        $html .= '.summary td{border:none;padding:3px 8px;font-size:11px}';
        $html .= '.summary .label{font-weight:bold}';
        $html .= '.footer{text-align:center;margin-top:15px;font-size:9px;color:#aaa}';
        $html .= '</style></head><body>';

        $html .= '<h1>' . htmlspecialchars($data['title'] ?? 'Export Data') . '</h1>';
        if (!empty($data['subtitle'])) {
            $html .= '<div class="subtitle">' . htmlspecialchars($data['subtitle']) . '</div>';
        }
        $html .= '<div class="meta">Diekspor: ' . $exportDate . '</div>';

        $html .= '<table><thead><tr>';
        foreach ($data['headers'] as $h) {
            $html .= '<th>' . htmlspecialchars($h) . '</th>';
        }
        $html .= '</tr></thead><tbody>';

        foreach ($data['rows'] as $row) {
            $html .= '<tr>';
            foreach ($row as $cell) {
                $html .= '<td>' . htmlspecialchars((string) $cell) . '</td>';
            }
            $html .= '</tr>';
        }
        $html .= '</tbody></table>';

        if (!empty($data['summary'])) {
            $html .= '<table class="summary">';
            foreach ($data['summary'] as $label => $value) {
                $html .= '<tr><td class="label">' . htmlspecialchars($label) . ':</td><td>' . htmlspecialchars((string) $value) . '</td></tr>';
            }
            $html .= '</table>';
        }

        $html .= '<div class="footer">SMA 15 Makassar LMS - Diekspor pada ' . $exportDate . '</div>';
        $html .= '</body></html>';

        $orientation = count($data['headers']) > 6 ? 'landscape' : 'portrait';
        $pdf = Pdf::loadHTML($html)->setPaper('a4', $orientation);

        return $pdf->download($filename . '.pdf');
    }

    private function monthName(int $month): string
    {
        $months = [
            1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
            5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
            9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember',
        ];
        return $months[$month] ?? '';
    }

    // =========================================
    // QUIZ RESULTS
    // GET /api/export/quiz-results/{quizId}
    // =========================================
    public function quizResults(Request $request, int $quizId)
    {
        $user = $request->user();
        $isAdmin = $user?->role === 'admin';
        $isGuru  = $user?->role === 'guru';

        // Guru dapat download Excel hanya jika admin mengizinkan guru melihat hasil ujian
        if (!$isAdmin) {
            if (!$isGuru || SystemSetting::getTeacherExamResultsHidden()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Anda tidak memiliki akses untuk mengekspor hasil quiz. Hubungi admin untuk mengaktifkan visibilitas hasil ujian.',
                ], 403);
            }
        }

        $request->validate([
            'format' => 'required|in:xlsx,pdf',
        ]);

        try {
            $format = $request->input('format');
            $quiz = Exam::where('type', 'quiz')->with(['classRoom', 'classes:id,name'])->findOrFail($quizId);
            $results = $quiz->results()
                ->with(['student:id,name,nisn,nomor_tes,class_id', 'student.classRoom:id,name'])
                ->join('users', 'users.id', '=', 'exam_results.student_id')
                ->orderByRaw('users.name ASC')
                ->select('exam_results.*')
                ->get();

            // Load answers per student
            $allAnswers = \App\Models\Answer::where('exam_id', $quiz->id)
                ->with('question:id,type,points')
                ->get()
                ->groupBy('student_id');

            // Attach answers to each result
            foreach ($results as $result) {
                $result->setRelation('studentAnswers', $allAnswers->get($result->student_id, collect()));
            }

            $className = $quiz->classes->count() > 0
                ? $quiz->classes->pluck('name')->join(', ')
                : ($quiz->classRoom->name ?? '-');

            // Count total MC questions for this quiz
            $totalMcQuestions = $quiz->questions()->where('type', '!=', 'essay')->count();

            // Get all students from quiz's classes (including those who didn't take the quiz)
            $classIds = $quiz->classes->pluck('id')->toArray();
            if ($quiz->class_id && !in_array($quiz->class_id, $classIds)) {
                $classIds[] = $quiz->class_id;
            }
            $allClassStudents = \App\Models\User::where('role', 'siswa')
                ->whereIn('class_id', $classIds)
                ->with('classRoom:id,name')
                ->orderBy('name')
                ->get(['id', 'name', 'nisn', 'nomor_tes', 'class_id']);

            $resultStudentIds = $results->pluck('student_id')->toArray();
            $missingStudents = $allClassStudents->filter(fn($s) => !in_array($s->id, $resultStudentIds));

            if ($format === 'xlsx') {
                return $this->generateQuizResultsExcel($quiz, $results, $className, $totalMcQuestions, $missingStudents);
            }

            return $this->generateQuizResultsPdf($quiz, $results, $className, $totalMcQuestions, $missingStudents);
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::error('[Export] quizResults failed: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
            ]);
            return response()->json([
                'success' => false,
                'message' => 'Export gagal: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Generate quiz results XLSX.
     */
    private function generateQuizResultsExcel(Exam $quiz, $results, string $className, int $totalMcQuestions = 0, $missingStudents = null)
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Hasil Quiz');

        // --- Info header (rows 1-3) ---
        $sheet->mergeCells('A1:J1');
        $sheet->setCellValue('A1', 'Hasil Quiz: ' . $quiz->title);
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $sheet->getStyle('A1')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

        $sheet->mergeCells('A2:J2');
        $sheet->setCellValue('A2', 'Mata Pelajaran: ' . ($quiz->subject ?? '-') . '  |  Kelas: ' . $className . '  |  Durasi: ' . $quiz->duration . ' menit');
        $sheet->getStyle('A2')->getFont()->setSize(11)->setItalic(true);
        $sheet->getStyle('A2')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

        $sheet->mergeCells('A3:J3');
        $sheet->setCellValue('A3', 'Diekspor: ' . now()->format('d/m/Y H:i'));
        $sheet->getStyle('A3')->getFont()->setSize(9)->setColor(new \PhpOffice\PhpSpreadsheet\Style\Color('FF666666'));
        $sheet->getStyle('A3')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

        // --- Column headers (row 5) ---
        $headerRow = 5;
        $headers = ['No', 'Nama Siswa', 'NIS', 'Kelas', 'Benar', 'Salah', 'Nilai Essay', 'Nilai Total', 'Persentase', 'Status'];
        $cols = range('A', 'J');

        foreach ($headers as $idx => $header) {
            $cell = $cols[$idx] . $headerRow;
            $sheet->setCellValue($cell, $header);
        }

        // Header styling - purple fill for quiz
        $headerStyle = [
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF'], 'size' => 11],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '7C3AED']],
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN]],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
        ];
        $sheet->getStyle("A{$headerRow}:J{$headerRow}")->applyFromArray($headerStyle);

        // --- Data rows ---
        $dataRow = $headerRow + 1;
        $totalScore = 0;
        $passCount = 0;
        $passingScore = $quiz->passing_score ?? 75;

        foreach ($results as $i => $result) {
            $row = $dataRow + $i;

            // Count correct/wrong from answers and essay scores
            $correct = 0;
            $wrong = 0;
            $hasEssay = false;
            $essayScore = 0;
            $essayMaxScore = 0;

            if ($result->studentAnswers) {
                foreach ($result->studentAnswers as $answer) {
                    $qType = $answer->question->type ?? 'multiple_choice';
                    if ($qType === 'essay') {
                        $hasEssay = true;
                        $essayMaxScore += ($answer->question->points ?? 0);
                        if ($answer->score !== null) {
                            $essayScore += $answer->score;
                        }
                    } else {
                        if ($answer->is_correct) {
                            $correct++;
                        } else {
                            $wrong++;
                        }
                    }
                }
            }

            $pct = $result->max_score > 0 ? round(($result->total_score / $result->max_score) * 100, 2) : 0;
            $status = $pct >= $passingScore ? 'Lulus' : 'Tidak Lulus';

            // Nilai essay display
            $nilaiEssay = $hasEssay ? $essayScore . '/' . $essayMaxScore : '-';

            $sheet->setCellValue('A' . $row, $i + 1);
            $sheet->setCellValue('B' . $row, $result->student->name ?? '-');
            $sheet->setCellValue('C' . $row, $result->student->nisn ?? '-');
            $sheet->setCellValue('D' . $row, $result->student->classRoom->name ?? '-');
            $sheet->setCellValue('E' . $row, $correct);
            $sheet->setCellValue('F' . $row, $wrong);
            $sheet->setCellValue('G' . $row, $nilaiEssay);
            $sheet->setCellValue('H' . $row, $result->total_score . '/' . ($result->max_score ?? 100));
            $sheet->setCellValue('I' . $row, $pct . '%');
            $sheet->setCellValue('J' . $row, $status);

            // Status color
            $statusColor = $status === 'Lulus' ? '27AE60' : 'E74C3C';
            $sheet->getStyle('J' . $row)->getFont()->setColor(new \PhpOffice\PhpSpreadsheet\Style\Color('FF' . $statusColor));
            $sheet->getStyle('J' . $row)->getFont()->setBold(true);

            // Alternating row color
            if ($i % 2 === 1) {
                $sheet->getStyle("A{$row}:J{$row}")->getFill()
                    ->setFillType(Fill::FILL_SOLID)
                    ->getStartColor()->setRGB('F5F3FF');
            }

            $totalScore += $pct;
            if ($status === 'Lulus') $passCount++;
        }

        // Add rows for students who didn't take the quiz
        $missingCount = 0;
        if ($missingStudents && $missingStudents->count() > 0) {
            $missingCount = $missingStudents->count();
            foreach ($missingStudents->values() as $j => $student) {
                $row = $dataRow + count($results) + $j;
                $idx = count($results) + $j;
                $sheet->setCellValue('A' . $row, $idx + 1);
                $sheet->setCellValue('B' . $row, $student->name ?? '-');
                $sheet->setCellValue('C' . $row, $student->nisn ?? '-');
                $sheet->setCellValue('D' . $row, $student->classRoom->name ?? '-');
                $sheet->setCellValue('E' . $row, '-');
                $sheet->setCellValue('F' . $row, '-');
                $sheet->setCellValue('G' . $row, '-');
                $sheet->setCellValue('H' . $row, '-');
                $sheet->setCellValue('I' . $row, '-');
                $sheet->setCellValue('J' . $row, 'Tidak Mengerjakan');

                // Status color - orange for not attempted
                $sheet->getStyle('J' . $row)->getFont()->setColor(new \PhpOffice\PhpSpreadsheet\Style\Color('FFFF8C00'));
                $sheet->getStyle('J' . $row)->getFont()->setBold(true);

                if ($idx % 2 === 1) {
                    $sheet->getStyle("A{$row}:J{$row}")->getFill()
                        ->setFillType(Fill::FILL_SOLID)
                        ->getStartColor()->setRGB('F5F3FF');
                }
            }
        }

        $totalRows = count($results) + $missingCount;
        $lastDataRow = $dataRow + $totalRows - 1;

        // Data borders
        if ($totalRows > 0) {
            $sheet->getStyle("A{$dataRow}:J{$lastDataRow}")->applyFromArray([
                'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN]],
                'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
            ]);
            // Center columns
            $sheet->getStyle("A{$dataRow}:A{$lastDataRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("D{$dataRow}:J{$lastDataRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        }

        // --- Summary section ---
        $summaryRow = $lastDataRow + 2;
        $tookQuizCount = count($results);
        $count = $totalRows;
        $avgScore = $tookQuizCount > 0 ? round($totalScore / $tookQuizCount, 2) : 0;
        $failCount = $tookQuizCount - $passCount;

        $summaryData = [
            ['Total Siswa', $count],
            ['Mengerjakan', $tookQuizCount],
            ['Tidak Mengerjakan', $missingCount],
            ['Rata-rata Nilai', $avgScore . '%'],
            ['Lulus (≥' . $passingScore . '%)', $passCount],
            ['Tidak Lulus', $failCount],
            ['Persentase Kelulusan', $tookQuizCount > 0 ? round(($passCount / $tookQuizCount) * 100, 1) . '%' : '0%'],
        ];

        $sheet->setCellValue('A' . $summaryRow, 'RINGKASAN');
        $sheet->getStyle('A' . $summaryRow)->getFont()->setBold(true)->setSize(11);
        $summaryRow++;

        foreach ($summaryData as $item) {
            $sheet->setCellValue('A' . $summaryRow, $item[0]);
            $sheet->setCellValue('B' . $summaryRow, $item[1]);
            $sheet->getStyle('A' . $summaryRow)->getFont()->setBold(true);
            $summaryRow++;
        }

        // Column widths
        $widths = ['A' => 5, 'B' => 25, 'C' => 15, 'D' => 12, 'E' => 8, 'F' => 8, 'G' => 14, 'H' => 14, 'I' => 12, 'J' => 18];
        foreach ($widths as $col => $w) {
            $sheet->getColumnDimension($col)->setWidth($w);
        }

        // Write to temp file and return
        $filename = 'Hasil_Quiz_' . str_replace(' ', '_', $this->sanitizeFilename($quiz->title)) . '_' . date('Y-m-d');
        $tempFile = tempnam(sys_get_temp_dir(), 'xlsx_');
        $writer = new Xlsx($spreadsheet);
        $writer->save($tempFile);

        return response()->download($tempFile, $filename . '.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend(true);
    }

    /**
     * Generate quiz results PDF.
     */
    private function generateQuizResultsPdf(Exam $quiz, $results, string $className, int $totalMcQuestions = 0, $missingStudents = null)
    {
        $rows = [];
        $passingScore = $quiz->passing_score ?? 75;

        foreach ($results as $i => $result) {
            $correct = 0;
            $wrong = 0;
            $essayScore = 0;
            $essayMaxScore = 0;
            $hasEssay = false;

            if ($result->studentAnswers) {
                foreach ($result->studentAnswers as $answer) {
                    $qType = $answer->question->type ?? 'multiple_choice';
                    if ($qType === 'essay') {
                        $hasEssay = true;
                        $essayMaxScore += ($answer->question->points ?? 0);
                        if ($answer->score !== null) {
                            $essayScore += $answer->score;
                        }
                    } else {
                        if ($answer->is_correct) $correct++;
                        else $wrong++;
                    }
                }
            }

            $pct = $result->max_score > 0 ? round(($result->total_score / $result->max_score) * 100, 2) : 0;
            $status = $pct >= $passingScore ? 'Lulus' : 'Tidak Lulus';

            $rows[] = [
                'no' => $i + 1,
                'name' => $result->student->name ?? '-',
                'nisn' => $result->student->nisn ?? '-',
                'kelas' => $result->student->classRoom->name ?? '-',
                'benar' => $correct,
                'salah' => $wrong,
                'essay' => $hasEssay ? $essayScore . '/' . $essayMaxScore : '-',
                'skor' => $result->total_score . '/' . ($result->max_score ?? 100),
                'pct' => $pct,
                'status' => $status,
            ];
        }

        // Add missing students
        $missingCount = 0;
        if ($missingStudents && $missingStudents->count() > 0) {
            $missingCount = $missingStudents->count();
            foreach ($missingStudents->values() as $j => $student) {
                $rows[] = [
                    'no' => count($results) + $j + 1,
                    'name' => $student->name ?? '-',
                    'nisn' => $student->nisn ?? '-',
                    'kelas' => $student->classRoom->name ?? '-',
                    'benar' => '-',
                    'salah' => '-',
                    'essay' => '-',
                    'skor' => '-',
                    'pct' => 0,
                    'status' => 'Tidak Mengerjakan',
                ];
            }
        }

        $totalCount = count($rows);
        $tookQuizRows = collect($rows)->where('status', '!=', 'Tidak Mengerjakan');
        $avgScore = $tookQuizRows->count() > 0 ? round($tookQuizRows->avg('pct'), 2) : 0;
        $passCount = $tookQuizRows->where('status', 'Lulus')->count();

        $html = $this->quizResultsPdfHtml($quiz, $className, $rows, $totalCount, $avgScore, $passCount, $missingCount, $passingScore);

        $pdf = Pdf::loadHTML($html)->setPaper('a4', 'landscape');
        $filename = 'Hasil_Quiz_' . str_replace(' ', '_', $this->sanitizeFilename($quiz->title)) . '_' . date('Y-m-d') . '.pdf';

        return $pdf->download($filename);
    }

    private function quizResultsPdfHtml(Exam $quiz, string $className, array $rows, int $total, float $avg, int $pass, int $missingCount = 0, int $passingScore = 75): string
    {
        $exportDate = now()->format('d/m/Y H:i');
        $tookCount = $total - $missingCount;
        $failCount = $tookCount - $pass;
        $passPct = $tookCount > 0 ? round(($pass / $tookCount) * 100, 1) : 0;

        $html = '<!DOCTYPE html><html><head><meta charset="UTF-8">';
        $html .= '<style>';
        $html .= 'body{font-family:Arial,sans-serif;font-size:11px;margin:15px 20px;color:#222}';
        $html .= 'h1{font-size:16px;text-align:center;margin:0 0 4px;color:#7C3AED}';
        $html .= '.subtitle{text-align:center;font-size:11px;color:#555;margin-bottom:2px}';
        $html .= '.meta{text-align:center;font-size:9px;color:#888;margin-bottom:12px}';
        $html .= 'table{width:100%;border-collapse:collapse;margin-bottom:12px}';
        $html .= 'th,td{border:1px solid #444;padding:5px 7px}';
        $html .= 'th{background:#7C3AED;color:#fff;font-weight:bold;text-align:center;font-size:10px}';
        $html .= 'td{font-size:10px}';
        $html .= 'tr:nth-child(even){background:#F5F3FF}';
        $html .= '.center{text-align:center}';
        $html .= '.lulus{color:#27ae60;font-weight:bold}';
        $html .= '.tidak{color:#e74c3c;font-weight:bold}';
        $html .= '.belum{color:#ff8c00;font-weight:bold}';
        $html .= '.summary{margin-top:8px}';
        $html .= '.summary td{border:none;padding:3px 8px;font-size:11px}';
        $html .= '.summary .label{font-weight:bold;width:180px}';
        $html .= '.footer{text-align:center;margin-top:15px;font-size:9px;color:#aaa}';
        $html .= '</style></head><body>';

        $html .= '<h1>' . htmlspecialchars('Hasil Quiz: ' . $quiz->title) . '</h1>';
        $html .= '<div class="subtitle">Mata Pelajaran: ' . htmlspecialchars($quiz->subject ?? '-') . ' | Kelas: ' . htmlspecialchars($className) . ' | Durasi: ' . $quiz->duration . ' menit</div>';
        $html .= '<div class="meta">Diekspor: ' . $exportDate . '</div>';

        $html .= '<table><thead><tr>';
        foreach (['No', 'Nama Siswa', 'NIS', 'Kelas', 'Benar', 'Salah', 'Nilai Essay', 'Nilai Total', 'Persentase', 'Status'] as $h) {
            $html .= '<th>' . $h . '</th>';
        }
        $html .= '</tr></thead><tbody>';

        foreach ($rows as $r) {
            $cls = $r['status'] === 'Lulus' ? 'lulus' : ($r['status'] === 'Tidak Mengerjakan' ? 'belum' : 'tidak');
            $html .= '<tr>';
            $html .= '<td class="center">' . $r['no'] . '</td>';
            $html .= '<td>' . htmlspecialchars($r['name']) . '</td>';
            $html .= '<td class="center">' . htmlspecialchars($r['nisn']) . '</td>';
            $html .= '<td class="center">' . htmlspecialchars($r['kelas']) . '</td>';
            $html .= '<td class="center">' . $r['benar'] . '</td>';
            $html .= '<td class="center">' . $r['salah'] . '</td>';
            $html .= '<td class="center">' . $r['essay'] . '</td>';
            $html .= '<td class="center">' . $r['skor'] . '</td>';
            $html .= '<td class="center">' . ($r['pct'] ? $r['pct'] . '%' : '-') . '</td>';
            $html .= '<td class="center ' . $cls . '">' . $r['status'] . '</td>';
            $html .= '</tr>';
        }

        $html .= '</tbody></table>';

        $html .= '<table class="summary">';
        $html .= '<tr><td class="label">Total Siswa:</td><td>' . $total . '</td></tr>';
        $html .= '<tr><td class="label">Mengerjakan:</td><td>' . $tookCount . '</td></tr>';
        $html .= '<tr><td class="label">Tidak Mengerjakan:</td><td>' . $missingCount . '</td></tr>';
        $html .= '<tr><td class="label">Rata-rata Nilai:</td><td>' . $avg . '%</td></tr>';
        $html .= '<tr><td class="label">Lulus (≥' . $passingScore . '%):</td><td>' . $pass . '</td></tr>';
        $html .= '<tr><td class="label">Tidak Lulus:</td><td>' . $failCount . '</td></tr>';
        $html .= '<tr><td class="label">Persentase Kelulusan:</td><td>' . $passPct . '%</td></tr>';
        $html .= '</table>';

        $html .= '<div class="footer">SMA 15 Makassar LMS - Diekspor pada ' . $exportDate . '</div>';
        $html .= '</body></html>';

        return $html;
    }
}
