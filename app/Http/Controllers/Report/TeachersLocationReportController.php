<?php

namespace App\Http\Controllers\Report;

use App\Exports\TeachersLocationReportExport;
use App\Http\Controllers\Controller;
use App\Models\Teacher;
use App\Services\TeachersLocationReportService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Maatwebsite\Excel\Facades\Excel;

/** تقرير التسويق للمعلمين: الدولة × المنهج، والمادة والنوع والحالة — صلاحية قائمة المعلمين (TeacherPolicy::viewAny) */
class TeachersLocationReportController extends Controller
{
    public function __construct(private readonly TeachersLocationReportService $reportService) {}

    public function index(Request $request)
    {
        $this->authorize('viewAny', Teacher::class);

        return $this->success($this->reportService->getReport($this->filters($request)));
    }

    public function teachers(Request $request)
    {
        $this->authorize('viewAny', Teacher::class);

        $request->validate(['per_page' => ['nullable', 'integer', 'min:1', 'max:100']]);

        return $this->paginate($this->reportService->teachers($this->filters($request), $request->integer('per_page', 25)));
    }

    public function export(Request $request)
    {
        $this->authorize('viewAny', Teacher::class);

        $filters = $this->filters($request);

        return Excel::download(new TeachersLocationReportExport($this->reportService, $filters), 'teachers-location-report.xlsx');
    }

    private function filters(Request $request): array
    {
        return $request->validate([
            // رقم، أو none: بلا دولة — صف "دولة غير محددة" في التقرير
            'country_id' => ['nullable', Rule::when(
                $request->input('country_id') !== TeachersLocationReportService::NO_LOCATION,
                ['integer', 'exists:countries,id'],
            )],
            'curriculum_id' => ['nullable', 'integer', 'exists:curricula,id'],
            'subject_id' => ['nullable', 'integer', 'exists:subjects,id'],
            'teacher_type' => ['nullable', Rule::in(TeachersLocationReportService::TEACHER_TYPES)],
            'status' => ['nullable', Rule::in(TeachersLocationReportService::STATUSES)],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);
    }
}
