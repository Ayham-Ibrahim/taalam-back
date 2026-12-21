<?php

namespace App\Http\Controllers\Report;

use App\Exports\TeacherStudentsReportExport;
use App\Http\Controllers\Controller;
use App\Models\Student;
use App\Services\TeacherStudentsReportService;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Facades\Excel;

class TeacherStudentsReportController extends Controller
{
    public function __construct(private readonly TeacherStudentsReportService $reportService) {}

    public function index(Request $request)
    {
        $this->authorize('viewAny', Student::class);
        $this->validateFilters($request);

        return $this->success($this->reportService->getReport(
            $request->input('from'),
            $request->input('to'),
            $request->integer('teacher_id') ?: null,
        ));
    }

    public function export(Request $request)
    {
        $this->authorize('viewAny', Student::class);
        $this->validateFilters($request);

        return Excel::download(
            new TeacherStudentsReportExport($this->reportService, $request->only(['from', 'to', 'teacher_id'])),
            'teacher-students-report.xlsx',
        );
    }

    private function validateFilters(Request $request): void
    {
        $request->validate([
            'from' => ['nullable', 'date_format:Y-m'],
            'to' => ['nullable', 'date_format:Y-m', 'after_or_equal:from'],
            'teacher_id' => ['nullable', 'integer'],
        ]);
    }
}
