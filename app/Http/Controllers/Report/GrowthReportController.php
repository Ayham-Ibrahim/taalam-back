<?php

namespace App\Http\Controllers\Report;

use App\Exports\GrowthReportExport;
use App\Http\Controllers\Controller;
use App\Services\GrowthReportService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;

/** نمو المنصة مقابل الفترة السابقة — المالية للأدمن والمحاسب، والباقي للأدمن فقط. الافتراضي: الشهر الحالي حتى الآن. */
class GrowthReportController extends Controller
{
    /** إعادة الحساب بتجاوز الكاش ثقيلة — حد لكل مستخدم في الدقيقة */
    private const FRESH_PER_MINUTE = 3;

    public function __construct(private readonly GrowthReportService $service) {}

    public function index(Request $request)
    {
        $this->authorize('view-finance-reports');

        [$from, $to] = $this->period($request);

        $fresh = $request->boolean('fresh');
        if ($fresh && ! RateLimiter::attempt('growth-report-fresh:'.$request->user()->id, self::FRESH_PER_MINUTE, fn () => true)) {
            return $this->error('تم تحديث التقرير قبل قليل، حاول بعد دقيقة', 429);
        }

        return $this->success($this->service->getReport($from, $to, $request->user()->isAdmin(), $fresh));
    }

    public function export(Request $request)
    {
        $this->authorize('view-finance-reports');

        [$from, $to] = $this->period($request);

        return Excel::download(
            new GrowthReportExport($this->service->getReport($from, $to, $request->user()->isAdmin()), 'period'),
            "growth-{$from->toDateString()}-to-{$to->toDateString()}.xlsx",
        );
    }

    /**
     * لائحة الطلاب المطابقين لعنصر ضمن breakdowns.students (منهج/مادة/صف/نشاط جلسات) — تغذّي درجاً
     * جانبياً فقط بصفحة "نمو المنصة"، وهي بيانات أدمن حصراً تماماً مثل breakdowns نفسها (لا المحاسب).
     */
    public function students(Request $request)
    {
        $this->authorize('view-finance-reports');
        abort_unless($request->user()->isAdmin(), 403);

        $id = fn (string $field, string $table) => ['nullable', Rule::when(
            $request->input($field) !== 'none',
            ['integer', "exists:{$table},id"],
        )];

        $filters = $request->validate([
            'curriculum_id' => $id('curriculum_id', 'curricula'),
            'grade' => ['nullable', Rule::when($request->input('grade') !== 'none', [Rule::in(range(1, 12))])],
            'subject_id' => ['nullable', 'integer', 'exists:subjects,id'],
            'has_sessions' => ['nullable', Rule::in(['yes', 'no'])],
            'joined_from' => ['nullable', 'date'],
            'joined_to' => ['nullable', 'date'],
            'sessions_from' => ['nullable', 'date'],
            'sessions_to' => ['nullable', 'date'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        return $this->paginate($this->service->students($filters, $request->integer('per_page', 10)));
    }

    /** مقارنة شهرين يختارهما المستخدم (first ثم second) — الشهر الجاري حتى الآن */
    public function compareMonths(Request $request)
    {
        $this->authorize('view-finance-reports');

        [$first, $second] = $this->months($request);

        return $this->success($this->service->compareMonths($first, $second, $request->user()->isAdmin()));
    }

    public function exportMonths(Request $request)
    {
        $this->authorize('view-finance-reports');

        [$first, $second] = $this->months($request);

        return Excel::download(
            new GrowthReportExport($this->service->compareMonths($first, $second, $request->user()->isAdmin()), 'months'),
            "growth-{$first}-vs-{$second}.xlsx",
        );
    }

    /** @return array{0: Carbon, 1: Carbon} */
    private function period(Request $request): array
    {
        $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'fresh' => ['nullable', 'boolean'],
        ]);

        if (! $request->filled('from') && ! $request->filled('to') && now()->day === 1) {
            // أول يوم في الشهر: ساعات منه مقابل ساعات من الشهر السابق عيّنة لا معنى لها — الافتراضي الشهر الماضي كاملاً
            $from = now()->subMonthNoOverflow()->startOfMonth();
            $to = now()->subMonthNoOverflow()->endOfMonth();
        } else {
            $from = $request->filled('from') ? Carbon::parse($request->string('from'))->startOfDay() : now()->startOfMonth();
            // نهاية في المستقبل تُقصّ إلى الآن: فترة لم تكتمل تُقارن بفترة كاملة فتبدو تراجعاً وهمياً
            $to = $request->filled('to') ? Carbon::parse($request->string('to'))->endOfDay() : now();
            $to = $to->min(now());
        }

        if ($from->gt($to)) {
            throw ValidationException::withMessages(['from' => ['تاريخ البداية لا يمكن أن يكون في المستقبل']]);
        }

        $months = ($to->year - $from->year) * 12 + ($to->month - $from->month) + 1;
        if ($months > GrowthReportService::MAX_MONTHS) {
            throw ValidationException::withMessages([
                'to' => ['أقصى مدة للتقرير '.GrowthReportService::MAX_MONTHS.' شهراً'],
            ]);
        }

        return [$from, $to];
    }

    /** @return array{0: string, 1: string} */
    private function months(Request $request): array
    {
        $currentMonth = now()->format('Y-m');
        $request->validate([
            'first' => ['required', 'date_format:Y-m', 'before_or_equal:'.$currentMonth],
            'second' => ['required', 'date_format:Y-m', 'before_or_equal:'.$currentMonth],
        ], [
            'first.before_or_equal' => 'لا يمكن اختيار شهر في المستقبل',
            'second.before_or_equal' => 'لا يمكن اختيار شهر في المستقبل',
        ]);

        return [$request->string('first')->toString(), $request->string('second')->toString()];
    }
}
