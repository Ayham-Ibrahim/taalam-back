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
use App\Models\Teacher;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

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
