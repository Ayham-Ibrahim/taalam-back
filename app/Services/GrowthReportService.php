<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Booking;
use App\Models\ClassSession;
use App\Models\Employee;
use App\Models\EmployeeSalary;
use App\Models\Enrollment;
use App\Models\Payment;
use App\Models\SessionAttendee;
use App\Models\Student;
use App\Models\Subject;
use App\Models\Teacher;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * نمو المنصة: مؤشرات فترة مقابل الفترة السابقة المماثلة لها + اتجاه آخر 12 شهراً.
 * - الفترة السابقة: أشهر كاملة ← نفس عدد الأشهر الكاملة قبلها؛ جزء من شهر يبدأ من أوله ← نفس
 *   الأيام من الشهر السابق حتى نفس الساعة (كي لا يبدو منتصف كل شهر أو اليوم الجاري تراجعاً)؛
 *   غير ذلك ← فترة بنفس الطول تسبقها مباشرة. النهاية لا تتجاوز الآن (قصّها مسؤولية المتحكم).
 * - صافي الربح: أرباح PlatformNetProfitService نفسها، وراتب كل شهر يُوزَّع بنسبة أيامه الداخلة في
 *   الفترة (وإلا تُطرح رواتب شهرين كاملين من فترة تعبر حدود شهر). كشوف الرواتب تُولَّد يدوياً، فالأشهر
 *   بعد آخر كشف مولَّد تُقدَّر رواتبها بمجموع الرواتب الأساسية الحالية — وإلا يبدو الشهر الجاري بلا
 *   رواتب فيظهر نمو وهمي. هذه الأشهر تُعاد في estimatedSalaryMonths ليعلَّم الرقم "تقديري".
 *   مصاريف المنصة تُطرح كما في تقرير الأرباح (بنود مؤرَّخة — لا توزيع بالأيام).
 * - أرباح الحصص مفصولة: منعقدة، وغياب الطلاب (ربح فعلي بعد تعويض المعلم)، ومحتجزة لغياب المعلم
 *   (تبقى للمنصة حتى تُنشأ تعويضية فتنتقل للمعلم). operatingNetProfit = الصافي بلا المحتجزة، كي لا
 *   يظهر غياب المعلمين نمواً في الأرباح. فترة هي جزء من يوم واحد: الأرباح null (لا مقارنة عادلة).
 * - compareMonths: شهران يختارهما المستخدم بنفس المؤشرات والقواعد.
 * - الطلاب الجدد: بلا حسابات الزوار (حجز التجربة بلا تسجيل) — مقسَّمون حسب مصدر التسجيل
 *   (Student::registrationSource) فيساوي مجموعُ الأقسام الإجمالي. المعلمون: ذاتي أو أنشأه الأدمن
 *   (دعوة/إنشاء/استيراد — من سجل التدقيق).
 * - تحويل التجربة: دفع خلال TRIAL_WINDOW_DAYS من أول حجز تجربة، ولا يدخل إلا من انتهت نافذته.
 * - المحذوفون (soft delete) يبقون في أرقام التسجيل كي لا يتغير التاريخ بأثر رجعي.
 * - المؤشرات غير المالية للأدمن فقط؛ المحاسب يرى المالية وحدها.
 */
class GrowthReportService
{
    public const MAX_MONTHS = PlatformNetProfitService::MAX_MONTHS;

    public const TREND_MONTHS = 12;

    public const TRIAL_WINDOW_DAYS = 14;

    private const CACHE_SECONDS = 600;

    /**
     * الأشهر المنتهية (برواتب فعلية) تتغير نادراً — كاش أطول، لكن ساعة فقط: إنشاء تعويضية لجلسة فائتة
     * ينقل قيمتها للمعلم فيتغير شهرها الماضي في تقرير الأرباح
     */
    private const CLOSED_MONTH_CACHE_SECONDS = 3600;

    private const PROFIT_METRICS = ['heldSessionsProfit', 'studentNoShowProfit', 'supportProfit', 'teacherAbsentHeldValue', 'totalProfit', 'salaries', 'expenses', 'netProfit', 'operatingNetProfit'];

    private const ADMIN_CREATED_TEACHER_ACTIONS = ['teacher.invited', 'teacher.account_created'];

    private bool $payrollLoaded = false;

    private ?string $lastGeneratedPayrollMonth = null;

    private float $estimatedMonthlyPayroll = 0.0;

    public function __construct(
        private readonly PlatformNetProfitService $netProfit,
        private readonly EmployeePayrollService $payroll,
    ) {}

    public function getReport(Carbon $from, Carbon $to, bool $includeOperational, bool $fresh = false): array
    {
        $from = $from->copy()->startOfDay();
        [$prevFrom, $prevTo] = $this->previousPeriod($from, $to);

        // النهاية قد تكون "الآن" — مفتاح بالدقيقة العاشرة كي لا يُنشأ مفتاح لكل طلب
        $key = 'growth-report:v6:'.implode(':', [$from->toDateString(), $to->format('Y-m-d H'), intdiv($to->minute, 10), (int) $includeOperational]);

        if ($fresh) {
            Cache::forget($key);
            foreach ($this->trendMonths() as $month) {
                Cache::forget($this->trendMonthKey($month->format('Y-m'), $includeOperational));
            }
        }

        $report = Cache::remember($key, self::CACHE_SECONDS, function () use ($from, $to, $prevFrom, $prevTo, $includeOperational) {
            [$current, $currentEstimated] = $this->metrics($from, $to, $includeOperational);
            [$previous, $previousEstimated] = $this->metrics($prevFrom, $prevTo, $includeOperational);

            $kpis = [];
            foreach ($current as $group => $values) {
                foreach ($values as $name => $value) {
                    $kpis[$group][$name] = $this->compare($value, $previous[$group][$name]);
                }
            }

            return [
                'currency' => Employee::BASE_CURRENCY,
                'period' => [
                    'from' => $from->toDateString(),
                    'to' => $to->toDateString(),
                    'compareFrom' => $prevFrom->toDateString(),
                    'compareTo' => $prevTo->toDateString(),
                ],
                'kpis' => $kpis,
                'breakdowns' => $includeOperational ? $this->breakdowns($from, $to) : null,
                'estimatedSalaryMonths' => ['current' => $currentEstimated, 'previous' => $previousEstimated],
                'generatedAt' => now()->toIso8601String(),
            ];
        });

        // الاتجاه مستقل عن الفترة المختارة: كاش منفصل لكل شهر فلا يُعاد حسابه مع كل فلتر
        return $report + ['trend' => $this->trend($includeOperational)];
    }

    /**
     * مقارنة شهرين يختارهما المستخدم — كل شهر كاملاً، والشهر الجاري حتى الآن (partial). change =
     * الثاني − الأول. نفس مؤشرات getReport ونفس قواعدها (الرواتب، المحتجز، الزوار...).
     */
    public function compareMonths(string $first, string $second, bool $includeOperational): array
    {
        $key = 'growth-months:v6:'.implode(':', [$first, $second, now()->format('Y-m-d H'), intdiv(now()->minute, 10), (int) $includeOperational]);

        return Cache::remember($key, self::CACHE_SECONDS, function () use ($first, $second, $includeOperational) {
            $months = [];
            $metrics = [];
            $estimated = [];

            foreach (['first' => $first, 'second' => $second] as $slot => $month) {
                $from = Carbon::createFromFormat('!Y-m', $month);
                $to = $from->copy()->endOfMonth()->min(now());

                $months[$slot] = [
                    'month' => $month,
                    'from' => $from->toDateString(),
                    'to' => $to->toDateString(),
                    'partial' => $to->lt($from->copy()->endOfMonth()),
                ];
                [$metrics[$slot], $estimated[$slot]] = $this->metrics($from, $to, $includeOperational);
            }

            $kpis = [];
            foreach ($metrics['second'] as $group => $values) {
                foreach ($values as $name => $value) {
                    $kpis[$group][$name] = $this->compare($value, $metrics['first'][$group][$name]);
                }
            }

            return [
                'currency' => Employee::BASE_CURRENCY,
                'months' => $months,
                'kpis' => $kpis,
                'estimatedSalaryMonths' => $estimated,
                'generatedAt' => now()->toIso8601String(),
            ];
        });
    }

    /** @return array{0: Carbon, 1: Carbon} */
    private function previousPeriod(Carbon $from, Carbon $to): array
    {
        $prevTo = $from->copy()->subDay()->endOfDay();

        if ($from->day === 1 && $this->endsDay($to) && $to->isSameDay($to->copy()->endOfMonth())) {
            $months = ($to->year - $from->year) * 12 + ($to->month - $from->month) + 1;

            return [$from->copy()->subMonthsNoOverflow($months), $prevTo];
        }

        if ($from->day === 1 && $from->isSameMonth($to)) {
            return [$from->copy()->subMonthNoOverflow(), $to->copy()->subMonthNoOverflow()];
        }

        // إزاحة الطرفين بعدد أيام الفترة: فترة كاملة الأيام تنتهي قبلها مباشرة، وفترة تنتهي "الآن"
        // تقابلها نفس الساعات قبل ذلك العدد من الأيام
        $days = (int) $from->diffInDays($to->copy()->startOfDay()) + 1;

        return [$from->copy()->subDays($days), $to->copy()->subDays($days)];
    }

    /** نهاية يوم كامل (بلا اعتبار لأجزاء الثانية) — لا "الآن" في منتصف اليوم */
    private function endsDay(Carbon $at): bool
    {
        return $at->format('H:i:s') === '23:59:59';
    }

    /** @return array{0: array, 1: list<string>} المؤشرات + الأشهر المقدَّرة رواتبها */
    private function metrics(Carbon $from, Carbon $to, bool $includeOperational): array
    {
        $profit = $this->profit($from, $to);
        $metrics = ['finance' => $this->financeMetrics($from, $to, $profit)];

        if ($includeOperational) {
            $metrics['students'] = $this->studentMetrics($from, $to);
            $metrics['teachers'] = $this->teacherMetrics($from, $to);
            $metrics['activity'] = $this->activityMetrics($from, $to);
        }

        return [$metrics, $profit['estimatedMonths']];
    }

    private function financeMetrics(Carbon $from, Carbon $to, array $profit): array
    {
        $payments = Payment::where('status', 'paid')->whereBetween('paid_at', [$from, $to])
            ->selectRaw('COUNT(*) as cnt, COALESCE(SUM(amount), 0) as gross, COALESCE(SUM(platform_amount), 0) as platform')
            ->first();

        $count = (int) $payments->cnt;
        $gross = round((float) $payments->gross, 2);

        return [
            'grossRevenue' => $gross,
            'platformRevenue' => round((float) $payments->platform, 2),
            'paymentsCount' => $count,
            'averageOrderValue' => $count > 0 ? round($gross / $count, 2) : 0.0,
            ...array_intersect_key($profit, array_flip(self::PROFIT_METRICS)),
        ];
    }

    /**
     * الأرباح مفصَّلة (الإجمالي = منعقدة + غياب الطلاب + دعم أكاديمي + محتجزة لغياب المعلم). المحتجزة
     * لغياب المعلم وحدها معلّقة (تنتقل للمعلم بإنشاء تعويضية)، فـ operatingNetProfit = الصافي بدونها؛
     * قيمة غياب الطلاب (بعد تعويض المعلم عنها) ربح فعلي للمنصة فتبقى فيه.
     *
     * @return array<string, mixed>
     */
    private function profit(Carbon $from, Carbon $to): array
    {
        $this->loadPayroll();

        // تقرير الأرباح يكمل اليوم الأخير حتى نهايته: فترة تنتهي في منتصف يوم (الجاري، ومقابله في
        // الفترة السابقة) تُحسب أرباحها حتى نهاية اليوم السابق — في الفترتين معاً فتبقى المقارنة عادلة
        if (! $this->endsDay($to)) {
            // فترة هي جزء من يوم واحد: لا أمس داخلها، وأرباح يوم كامل مقابل جزء يوم مضللة — بلا أرباح
            if ($to->copy()->subDay()->lt($from)) {
                return array_fill_keys(self::PROFIT_METRICS, null) + ['estimatedMonths' => []];
            }

            $to = $to->copy()->subDay()->endOfDay();
        }

        $total = 0.0;
        $teacherAbsent = 0.0;
        $studentNoShow = 0.0;
        $support = 0.0;
        $salaries = 0.0;
        $expenses = 0.0;
        $estimated = [];

        foreach ($this->netProfit->getReport($from, $to)['months'] as $month) {
            $monthStart = Carbon::parse($month['from']);
            $coveredDays = (int) $monthStart->diffInDays(Carbon::parse($month['to'])) + 1;

            $monthSalaries = (float) $month['salaries'];
            if ($this->lastGeneratedPayrollMonth !== null && $month['month'] > $this->lastGeneratedPayrollMonth) {
                $monthSalaries = $this->estimatedMonthlyPayroll;
                $estimated[] = $month['month'];
            }

            $total += $month['totalProfit'];
            $teacherAbsent += $month['teacherAbsentProfit'];
            $studentNoShow += $month['studentNoShowProfit'];
            $support += $month['supportProfit'];
            $expenses += $month['expenses'];
            $salaries += $monthSalaries * $coveredDays / $monthStart->daysInMonth;
        }

        $net = $total - $salaries - $expenses;

        return [
            'heldSessionsProfit' => round($total - $teacherAbsent - $studentNoShow - $support, 2),
            'studentNoShowProfit' => round($studentNoShow, 2),
            'supportProfit' => round($support, 2),
            'teacherAbsentHeldValue' => round($teacherAbsent, 2),
            'totalProfit' => round($total, 2),
            'salaries' => round($salaries, 2),
            'expenses' => round($expenses, 2),
            'netProfit' => round($net, 2),
            'operatingNetProfit' => round($net - $teacherAbsent, 2),
            'estimatedMonths' => $estimated,
        ];
    }

    /**
     * التقدير فقط للأشهر التالية لآخر كشف مولَّد: قبل أول كشف لم تكن الرواتب تُدار بالنظام، وفجوة بين
     * كشفين قرار محاسبي — كلاهما يبقى كما في تقرير صافي الأرباح.
     */
    private function loadPayroll(): void
    {
        if ($this->payrollLoaded) {
            return;
        }

        $this->lastGeneratedPayrollMonth = EmployeeSalary::max('month');
        $this->estimatedMonthlyPayroll = $this->lastGeneratedPayrollMonth !== null ? $this->payroll->currentMonthlyBasePayroll() : 0.0;
        $this->payrollLoaded = true;
    }

    private function studentMetrics(Carbon $from, Carbon $to): array
    {
        // نفس ترتيب Student::registrationSource: ذاتي ← مستورد ← أخ ← أدمن
        $bySource = $this->newStudentsQuery($from, $to)
            ->leftJoin('users as creators', 'creators.id', '=', 'students.created_by')
            ->selectRaw('COUNT(*) as total')
            ->selectRaw('SUM(students.created_by IS NULL) as self')
            ->selectRaw('SUM(students.created_by IS NOT NULL AND students.imported = 1) as imported')
            ->selectRaw("SUM(students.created_by IS NOT NULL AND students.imported = 0 AND creators.role = 'student') as sibling")
            ->selectRaw("SUM(students.created_by IS NOT NULL AND students.imported = 0 AND (creators.role IS NULL OR creators.role <> 'student')) as admin")
            ->first();

        // أول دفعة مدفوعة للطالب وقعت داخل الفترة
        $firstTimePayers = Payment::where('status', 'paid')->where('amount', '>', 0)
            ->whereNotNull('student_id')
            ->groupBy('student_id')
            ->havingRaw('MIN(paid_at) BETWEEN ? AND ?', [$from, $to])
            ->pluck('student_id')
            ->count();

        return [
            'newStudents' => (int) $bySource->total,
            'newSelfRegistered' => (int) $bySource->self,
            'newImported' => (int) $bySource->imported,
            'newByAdmin' => (int) $bySource->admin,
            'newSiblings' => (int) $bySource->sibling,
            'newGuests' => Student::withTrashed()->whereBetween('students.created_at', [$from, $to])
                ->join('users', 'users.id', '=', 'students.user_id')
                ->where('users.account_type', User::ACCOUNT_GUEST)
                ->count(),
            'activeStudents' => SessionAttendee::whereHas('session', fn ($q) => $this->completedIn($q, $from, $to))
                ->whereIn('attendance', ['registered', 'present', 'partial'])
                ->distinct()
                ->count('student_id'),
            'firstTimePayers' => $firstTimePayers,
        ];
    }

    /** طلاب مسجَّلون فعلاً (بلا حسابات الزوار)، والمحذوفون ضمنهم */
    private function newStudentsQuery(Carbon $from, Carbon $to)
    {
        return Student::withTrashed()
            ->whereBetween('students.created_at', [$from, $to])
            ->join('users', 'users.id', '=', 'students.user_id')
            ->where('users.account_type', '<>', User::ACCOUNT_GUEST);
    }

    private function teacherMetrics(Carbon $from, Carbon $to): array
    {
        $new = Teacher::withTrashed()->whereBetween('created_at', [$from, $to]);
        $byAdmin = (clone $new)->whereIn('id', AuditLog::query()
            ->where('model_type', Teacher::class)
            ->whereIn('action', self::ADMIN_CREATED_TEACHER_ACTIONS)
            ->select('model_id'))
            ->count();
        $total = (clone $new)->count();

        return [
            'newTeachers' => $total,
            'newSelfRegistered' => $total - $byAdmin,
            'newByAdmin' => $byAdmin,
            'newlyVerified' => Teacher::withTrashed()->whereBetween('verified_at', [$from, $to])->count(),
            'activeTeachers' => $this->completedIn(ClassSession::query(), $from, $to)->distinct()->count('teacher_id'),
        ];
    }

    /**
     * تفصيل المعلمين/الطلاب الجدد حسب المنهج والمادة والصف — معلومات وصفية، لا تُقارَن بالفترة
     * السابقة (راجع compare()). مادة الطالب لا تُحدَّد عند التسجيل (ملفه فيه منهج/صف فقط)، فتُشتق من
     * أول حجز باقة أو اشتراك دورة له (أيهما أسبق)؛ بلا أي حجز/اشتراك بعد لا يدخل توزيع المواد إطلاقاً.
     */
    private function breakdowns(Carbon $from, Carbon $to): array
    {
        return [
            'teachers' => [
                'curricula' => $this->teacherPivotBreakdown('teacher_curriculum', 'curriculum_id', 'curricula', $from, $to),
                'subjects' => $this->teacherPivotBreakdown('teacher_subject', 'subject_id', 'subjects', $from, $to),
                'grades' => $this->teacherGradesBreakdown($from, $to),
                'sessionActivity' => $this->teacherSessionActivity($from, $to),
            ],
            'students' => [
                'curricula' => $this->studentCurriculaBreakdown($from, $to),
                'subjects' => $this->studentSubjectsBreakdown($from, $to),
                'grades' => $this->studentGradesBreakdown($from, $to),
            ],
        ];
    }

    /**
     * كل المعلمين (مش بس الجدد بالفترة) يلي عندن/ما عندن حصة مجدوَلة ضمن الفترة —
     * نفس منطق فلتر has_sessions+sessions_from/to بصفحة "إدارة المعلمين" بالضبط (بلا قيد على
     * حالة الحصة)، كي يطابق عدد النتائج تماماً لما يُضغط على أي رقم هون وينتقل لتلك الصفحة.
     * @return list<array{key: string, count: int}>
     */
    private function teacherSessionActivity(Carbon $from, Carbon $to): array
    {
        $hasSessionInRange = fn ($q) => $q->whereBetween('scheduled_at', [$from, $to]);

        return [
            ['key' => 'with_sessions', 'count' => Teacher::query()->whereHas('classSessions', $hasSessionInRange)->count()],
            ['key' => 'without_sessions', 'count' => Teacher::query()->whereDoesntHave('classSessions', $hasSessionInRange)->count()],
        ];
    }

    /** كل teacher_id له حصة مجدوَلة ضمن الفترة، بغض النظر عن حالة المعلم (محذوف أم لا) — نفس
     * أساس العدّ يلي تبنيه توزيعات المعلمين الجدد (withTrashed)، كي لديهم+ليس لديهم يساوي العدد الكلي دائماً تماماً */
    private function teacherIdsWithSessionsInRange(Carbon $from, Carbon $to): \Illuminate\Support\Collection
    {
        return DB::table('class_sessions')->whereBetween('scheduled_at', [$from, $to])->distinct()->pluck('teacher_id');
    }

    /** @return list<array{id: int, name: string, count: int, withSessions: int, withoutSessions: int}> */
    private function teacherPivotBreakdown(string $pivotTable, string $pivotColumn, string $table, Carbon $from, Carbon $to): array
    {
        $teacherIdsWithSessions = $this->teacherIdsWithSessionsInRange($from, $to);

        return DB::table($pivotTable)
            ->join('teachers', 'teachers.id', '=', "{$pivotTable}.teacher_id")
            ->join($table, "{$table}.id", '=', "{$pivotTable}.{$pivotColumn}")
            ->whereBetween('teachers.created_at', [$from, $to])
            ->select("{$table}.id as id", "{$table}.name_ar as name", "{$pivotTable}.teacher_id as teacher_id")
            ->get()
            ->groupBy('id')
            ->map(function ($rows) use ($teacherIdsWithSessions) {
                $count = $rows->count();
                $withSessions = $rows->pluck('teacher_id')->intersect($teacherIdsWithSessions)->count();

                return [
                    'id' => (int) $rows->first()->id,
                    'name' => $rows->first()->name,
                    'count' => $count,
                    'withSessions' => $withSessions,
                    'withoutSessions' => $count - $withSessions,
                ];
            })
            ->sortByDesc('count')
            ->values()
            ->all();
    }

    /** @return list<array{grade: int, count: int, withSessions: int, withoutSessions: int}> — المعلم يُحتسب بكل صف يدرّسه (grades مصفوفة) */
    private function teacherGradesBreakdown(Carbon $from, Carbon $to): array
    {
        $teacherIdsWithSessions = $this->teacherIdsWithSessionsInRange($from, $to);
        $counts = [];

        Teacher::withTrashed()->whereBetween('created_at', [$from, $to])
            ->whereNotNull('grades')
            ->get(['id', 'grades'])
            ->each(function ($teacher) use (&$counts, $teacherIdsWithSessions) {
                $hasSession = $teacherIdsWithSessions->contains($teacher->id);
                foreach ((array) $teacher->grades as $grade) {
                    $grade = (int) $grade;
                    $counts[$grade] ??= ['count' => 0, 'withSessions' => 0];
                    $counts[$grade]['count']++;
                    if ($hasSession) {
                        $counts[$grade]['withSessions']++;
                    }
                }
            });

        ksort($counts);

        return collect($counts)
            ->map(fn ($c, $grade) => [
                'grade' => $grade,
                'count' => $c['count'],
                'withSessions' => $c['withSessions'],
                'withoutSessions' => $c['count'] - $c['withSessions'],
            ])
            ->values()
            ->all();
    }

    /** كل student_id له حضور بحصة مجدوَلة ضمن الفترة — نظير teacherIdsWithSessionsInRange للطلاب */
    private function studentIdsWithSessionsInRange(Carbon $from, Carbon $to): \Illuminate\Support\Collection
    {
        return DB::table('session_attendees')
            ->join('class_sessions', 'class_sessions.id', '=', 'session_attendees.class_session_id')
            ->whereBetween('class_sessions.scheduled_at', [$from, $to])
            ->distinct()
            ->pluck('session_attendees.student_id');
    }

    /** @return list<array{id: int|null, name: string, count: int, withSessions: int, withoutSessions: int}> — id=null: طالب لم يحدّد منهجاً بعد */
    private function studentCurriculaBreakdown(Carbon $from, Carbon $to): array
    {
        $studentIdsWithSessions = $this->studentIdsWithSessionsInRange($from, $to);

        return $this->newStudentsQuery($from, $to)
            ->leftJoin('curricula', 'curricula.id', '=', 'students.curriculum_id')
            ->selectRaw("students.id as student_id, students.curriculum_id as id, COALESCE(curricula.name_ar, 'غير محدَّد') as name")
            ->get()
            ->groupBy('id')
            ->map(function ($rows) use ($studentIdsWithSessions) {
                $count = $rows->count();
                $withSessions = $rows->pluck('student_id')->intersect($studentIdsWithSessions)->count();

                return [
                    'id' => $rows->first()->id !== null ? (int) $rows->first()->id : null,
                    'name' => $rows->first()->name,
                    'count' => $count,
                    'withSessions' => $withSessions,
                    'withoutSessions' => $count - $withSessions,
                ];
            })
            ->sortByDesc('count')
            ->values()
            ->all();
    }

    /** @return list<array{grade: int|null, count: int, withSessions: int, withoutSessions: int}> — grade=null: طالب لم يحدّد صفاً بعد */
    private function studentGradesBreakdown(Carbon $from, Carbon $to): array
    {
        $studentIdsWithSessions = $this->studentIdsWithSessionsInRange($from, $to);

        return $this->newStudentsQuery($from, $to)
            ->selectRaw('students.id as student_id, students.grade as grade')
            ->get()
            ->groupBy('grade')
            ->map(function ($rows) use ($studentIdsWithSessions) {
                $count = $rows->count();
                $withSessions = $rows->pluck('student_id')->intersect($studentIdsWithSessions)->count();

                return [
                    'grade' => $rows->first()->grade !== null ? (int) $rows->first()->grade : null,
                    'count' => $count,
                    'withSessions' => $withSessions,
                    'withoutSessions' => $count - $withSessions,
                ];
            })
            ->sort(fn ($a, $b) => $a['grade'] === null ? ($b['grade'] === null ? 0 : 1) : ($b['grade'] === null ? -1 : $a['grade'] <=> $b['grade']))
            ->values()
            ->all();
    }

    /** @return list<array{id: int, name: string, count: int}> مبنية على أول حجز/اشتراك فعلي لكل طالب جديد */
    private function studentSubjectsBreakdown(Carbon $from, Carbon $to): array
    {
        $studentIds = $this->newStudentsQuery($from, $to)->pluck('students.id');
        $firstSubjectByStudent = $this->firstSubjectByStudent($studentIds);

        if ($firstSubjectByStudent === []) {
            return [];
        }

        $studentIdsWithSessions = $this->studentIdsWithSessionsInRange($from, $to);
        $subjectNames = Subject::whereIn('id', array_unique($firstSubjectByStudent))->pluck('name_ar', 'id');

        $grouped = [];
        foreach ($firstSubjectByStudent as $studentId => $subjectId) {
            $grouped[$subjectId] ??= ['count' => 0, 'withSessions' => 0];
            $grouped[$subjectId]['count']++;
            if ($studentIdsWithSessions->contains($studentId)) {
                $grouped[$subjectId]['withSessions']++;
            }
        }
        uasort($grouped, fn ($a, $b) => $b['count'] <=> $a['count']);

        return collect($grouped)
            ->map(fn ($c, $id) => [
                'id' => $id,
                'name' => $subjectNames[$id] ?? '',
                'count' => $c['count'],
                'withSessions' => $c['withSessions'],
                'withoutSessions' => $c['count'] - $c['withSessions'],
            ])
            ->values()
            ->all();
    }

    /**
     * أول مادة فعلية لكل طالب من مجموعة مُعطاة (أسبق حجز باقة أو اشتراك دورة له، أيهما أسبق) — نفس
     * منطق studentSubjectsBreakdown بالضبط، مستخرَج هون كي يُعاد استخدامه بفلتر students() للدرج.
     *
     * @return array<int, int> [student_id => subject_id] — طالب بلا أي حجز/اشتراك بمادة لا يظهر بالمصفوفة إطلاقاً
     */
    private function firstSubjectByStudent(\Illuminate\Support\Collection $studentIds): array
    {
        if ($studentIds->isEmpty()) {
            return [];
        }

        $bookingRows = DB::table('bookings')
            ->join('packages', 'packages.id', '=', 'bookings.package_id')
            ->whereIn('bookings.student_id', $studentIds)
            ->where('bookings.status', '!=', 'cancelled')
            ->select('bookings.student_id as student_id', 'packages.subject_id as subject_id', 'bookings.created_at as created_at');

        $rows = DB::table('enrollments')
            ->join('courses', 'courses.id', '=', 'enrollments.course_id')
            ->whereIn('enrollments.student_id', $studentIds)
            ->where('enrollments.status', '!=', 'cancelled')
            ->select('enrollments.student_id as student_id', 'courses.subject_id as subject_id', 'enrollments.created_at as created_at')
            ->unionAll($bookingRows)
            ->orderBy('created_at')
            ->get();

        $firstSubjectByStudent = [];
        foreach ($rows as $row) {
            if ($row->subject_id !== null && ! isset($firstSubjectByStudent[$row->student_id])) {
                $firstSubjectByStudent[$row->student_id] = (int) $row->subject_id;
            }
        }

        return $firstSubjectByStudent;
    }

    /**
     * لائحة الطلاب المطابقين لعنصر توزيع معيّن (منهج/مادة/صف/نشاط جلسات) — تغذّي درج "نمو المنصة"
     * الجانبي فقط، بنفس منطق breakdowns() بالضبط كي يطابق العدد المعروض هناك تماماً.
     * curriculum_id/grade يقبلان القيمة الحرفية "none" (طالب بلا منهج/صف محدَّد، مطابقاً لعنصر "غير محدَّد").
     */
    public function students(array $filters, int $perPage = 10): \Illuminate\Pagination\LengthAwarePaginator
    {
        $from = ! empty($filters['joined_from']) ? Carbon::parse($filters['joined_from'])->startOfDay() : Carbon::createFromTimestamp(0);
        $to = ! empty($filters['joined_to']) ? Carbon::parse($filters['joined_to'])->endOfDay() : now();

        $query = $this->newStudentsQuery($from, $to)
            ->select('students.*')
            ->with(['user:id,name,email,phone', 'curriculum:id,name_ar'])
            ->when(array_key_exists('curriculum_id', $filters) && $filters['curriculum_id'] !== null, fn ($q) => $filters['curriculum_id'] === 'none'
                ? $q->whereNull('students.curriculum_id')
                : $q->where('students.curriculum_id', (int) $filters['curriculum_id']))
            ->when(array_key_exists('grade', $filters) && $filters['grade'] !== null, fn ($q) => $filters['grade'] === 'none'
                ? $q->whereNull('students.grade')
                : $q->where('students.grade', (int) $filters['grade']))
            ->when(($filters['has_sessions'] ?? null) === 'yes', fn ($q) => $q->whereHas(
                'sessionAttendees.session',
                fn ($s) => $this->scopeSessionsByDate($s, $filters),
            ))
            ->when(($filters['has_sessions'] ?? null) === 'no', fn ($q) => $q->whereDoesntHave(
                'sessionAttendees.session',
                fn ($s) => $this->scopeSessionsByDate($s, $filters),
            ));

        if (($filters['subject_id'] ?? null) !== null) {
            $candidateIds = (clone $query)->pluck('students.id');
            $firstSubjectByStudent = $this->firstSubjectByStudent($candidateIds);
            $matchingIds = collect($firstSubjectByStudent)
                ->filter(fn ($subjectId) => $subjectId === (int) $filters['subject_id'])
                ->keys();
            $query->whereIn('students.id', $matchingIds);
        }

        return $query->orderByDesc('students.id')->paginate($perPage)->through(fn (Student $s) => [
            'id' => $s->id,
            'name' => $s->user?->name,
            'email' => $s->user?->email,
            'phone' => $s->user?->phone,
            'curriculum' => $s->curriculum?->name_ar,
            'grade' => $s->grade,
            'registeredAt' => $s->created_at?->toDateString(),
        ]);
    }

    private function scopeSessionsByDate($query, array $filters)
    {
        return $query
            ->when(! empty($filters['sessions_from']), fn ($q) => $q->whereDate('scheduled_at', '>=', $filters['sessions_from']))
            ->when(! empty($filters['sessions_to']), fn ($q) => $q->whereDate('scheduled_at', '<=', $filters['sessions_to']));
    }

    private function activityMetrics(Carbon $from, Carbon $to): array
    {
        $trials = Booking::whereBetween('created_at', [$from, $to])
            ->whereNotIn('status', ['cancelled', 'pending_payment', 'pending_teacher_confirmation'])
            ->whereHas('package', fn ($q) => $q->where('is_trial', true));

        // confirmed_at لا يُملأ إلا عند الدفع أو حجز الأدمن اليدوي — اليدوي (بلا دفع) منفصل
        // التمديد ليس اشتراكاً جديداً — إيراده يدخل في التقارير المالية لا في عدد الحجوزات
        $confirmedBookings = Booking::whereBetween('confirmed_at', [$from, $to])
            ->withoutExtensions()
            ->where('status', '!=', 'cancelled')
            ->whereHas('package', fn ($q) => $q->where('is_trial', false));
        $confirmedEnrollments = Enrollment::whereBetween('confirmed_at', [$from, $to])->where('status', '!=', 'cancelled');

        return [
            'completedSessions' => $this->completedIn(ClassSession::query(), $from, $to)->count(),
            'newBookings' => (clone $confirmedBookings)->where('is_manual', false)->count(),
            'newEnrollments' => (clone $confirmedEnrollments)->where('is_manual', false)->count(),
            'manualSubscriptions' => (clone $confirmedBookings)->where('is_manual', true)->count()
                + (clone $confirmedEnrollments)->where('is_manual', true)->count(),
            'trialBookings' => (clone $trials)->count(),
            'trialConversionRate' => $this->trialConversionRate($trials),
        ];
    }

    /** نسبة من دفعوا خلال TRIAL_WINDOW_DAYS من أول حجز تجربة لهم في الفترة — ممن انتهت نافذتهم فقط */
    private function trialConversionRate($trials): ?float
    {
        $cohort = (clone $trials)
            ->selectRaw('student_id, MIN(bookings.created_at) as trial_at')
            ->groupBy('student_id')
            ->havingRaw('MIN(bookings.created_at) <= ?', [now()->subDays(self::TRIAL_WINDOW_DAYS)])
            ->pluck('trial_at', 'student_id')
            ->map(fn ($at) => Carbon::parse($at));

        if ($cohort->isEmpty()) {
            return null;
        }

        $payments = Payment::where('status', 'paid')->where('amount', '>', 0)
            ->whereIn('student_id', $cohort->keys())
            ->whereBetween('paid_at', [$cohort->min(), $cohort->max()->copy()->addDays(self::TRIAL_WINDOW_DAYS)])
            ->get(['student_id', 'paid_at'])
            ->groupBy('student_id');

        $converted = $cohort->filter(fn (Carbon $trialAt, $studentId) => ($payments[$studentId] ?? collect())
            ->contains(fn ($p) => $p->paid_at->between($trialAt, $trialAt->copy()->addDays(self::TRIAL_WINDOW_DAYS))))
            ->count();

        return round($converted / $cohort->count() * 100, 1);
    }

    private function completedIn($query, Carbon $from, Carbon $to)
    {
        return $query->where('status', 'completed')->whereBetween('scheduled_at', [$from, $to]);
    }

    /** @return list<Carbon> أوائل أشهر الاتجاه، آخرها الشهر الحالي */
    private function trendMonths(): array
    {
        $start = now()->subMonthsNoOverflow(self::TREND_MONTHS - 1)->startOfMonth();

        return array_map(fn (int $i) => $start->copy()->addMonths($i), range(0, self::TREND_MONTHS - 1));
    }

    private function trend(bool $includeOperational): array
    {
        return array_map(function (Carbon $monthStart) use ($includeOperational) {
            $month = $monthStart->format('Y-m');
            $isCurrent = $monthStart->isSameMonth(now());
            $key = $this->trendMonthKey($month, $includeOperational);

            if (($cached = Cache::get($key)) !== null) {
                return $cached;
            }

            $row = $this->trendRow($month, $monthStart, $isCurrent ? now() : $monthStart->copy()->endOfMonth(), $includeOperational);
            // شهر برواتب مقدَّرة يتغير بمجرد توليد كشفه — لا يُخزَّن طويلاً
            $ttl = $isCurrent || $row['salariesEstimated'] ? self::CACHE_SECONDS : self::CLOSED_MONTH_CACHE_SECONDS;
            Cache::put($key, $row, $ttl);

            return $row;
        }, $this->trendMonths());
    }

    private function trendRow(string $month, Carbon $from, Carbon $to, bool $includeOperational): array
    {
        $profit = $this->profit($from, $to);

        $row = [
            'month' => $month,
            'platformRevenue' => round((float) Payment::where('status', 'paid')
                ->whereBetween('paid_at', [$from, $to])->sum('platform_amount'), 2),
            'netProfit' => $profit['netProfit'],
            'operatingNetProfit' => $profit['operatingNetProfit'],
            'teacherAbsentHeldValue' => $profit['teacherAbsentHeldValue'],
            'salariesEstimated' => $profit['estimatedMonths'] !== [],
        ];

        if ($includeOperational) {
            $row['newStudents'] = $this->newStudentsQuery($from, $to)->count();
            $row['newTeachers'] = Teacher::withTrashed()->whereBetween('created_at', [$from, $to])->count();
            $row['completedSessions'] = $this->completedIn(ClassSession::query(), $from, $to)->count();
        }

        return $row;
    }

    private function trendMonthKey(string $month, bool $includeOperational): string
    {
        return "growth-trend:v6:{$month}:".(int) $includeOperational;
    }

    private function compare(int|float|null $current, int|float|null $previous): array
    {
        $change = $current !== null && $previous !== null ? round($current - $previous, 2) : null;

        return [
            'current' => $current,
            'previous' => $previous,
            'change' => $change,
            // سابقة صفرية: لا نسبة (الفرونت يعرض "جديد")
            'changePct' => $change !== null && $previous != 0 ? round($change / abs($previous) * 100, 1) : null,
        ];
    }
}
