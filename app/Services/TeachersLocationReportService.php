<?php

namespace App\Services;

use App\Models\Country;
use App\Models\Curriculum;
use App\Models\Subject;
use App\Models\Teacher;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * تقرير التسويق للمعلمين — مقابل StudentsLocationReportService: توزيع المعلمين حسب الدولة × المنهج،
 * والمادة والنوع والحالة. على البيانات الموجودة فقط: المعلم له دولة (teachers.country_id) بلا ولاية،
 * ومناهجه ومواده من ملفه (teacher_curriculum / teacher_subject) — وهي متعددة، فالمعلم يُعد في كل
 * منهج/مادة له، ومجموع تلك الصفوف لا يساوي عدد المعلمين. أرقام صف المنهج/المادة أرقام معلميه الكلية.
 *
 * لكل مجموعة: عدد المعلمين، من باع فعلاً (حجز باقة أو اشتراك دورة مدفوع بمبلغ > 0)، من يدرّس حالياً
 * (حجز جارٍ — StudentsLocationReportService::runningCondition — أو اشتراك دورة confirmed/in_progress
 * مدفوع)، عدد الطلاب الدافعين (مميزين — الطالب مع معلمَين في نفس المجموعة يُعد مرة)، والإيراد
 * (amount_paid للحجوزات والاشتراكات المدفوعة — ما دفعه الطلاب، لا مستحق المعلم).
 *
 * الفلاتر (كلها اختيارية): الدولة، المنهج، المادة، نوع المعلم، حالة الحساب، وفترة التسجيل
 * (teachers.created_at — أيام كاملة بتوقيت المنصة REPORT_TIMEZONE).
 */
class TeachersLocationReportService
{
    private const PAID_BOOKING_STATUSES = ['confirmed', 'active', 'completed'];

    private const PAID_ENROLLMENT_STATUSES = ['confirmed', 'in_progress', 'completed'];

    private const RUNNING_ENROLLMENT_STATUSES = ['confirmed', 'in_progress'];

    /** قيمة فلتر country_id لمن لم يحدد دولته */
    public const NO_LOCATION = 'none';

    public const TEACHER_TYPES = ['school', 'university', 'training_center'];

    public const STATUSES = ['created', 'invited', 'active_unverified', 'pending_verification', 'verified', 'suspended', 'rejected'];

    public function getReport(array $filters): array
    {
        $teachers = $this->filtered($filters)
            ->toBase()
            ->select('teachers.id', 'teachers.country_id', 'teachers.teacher_type', 'teachers.status')
            ->get();
        $ids = $teachers->pluck('id');
        $stats = $this->salesStats($ids);
        $curricula = $this->pivot('teacher_curriculum', 'curriculum_id', $ids);
        $subjects = $this->pivot('teacher_subject', 'subject_id', $ids);
        $names = $this->names();

        $byLocation = $this->sumBy($teachers, fn ($t) => [(string) $t->country_id], $stats)
            ->map(fn (array $sum, string $key) => [
                'countryId' => $key === '' ? null : (int) $key,
                'country' => $key === '' ? null : $names['countries'][(int) $key] ?? null,
            ] + $sum)
            ->sortByDesc('teachers')
            ->values();

        $byCurriculum = $this->sumBy($teachers, fn ($t) => $this->keys($curricula, $t->id), $stats)
            ->map(fn (array $sum, string $key) => [
                'curriculumId' => $key === '' ? null : (int) $key,
                'curriculum' => $key === '' ? null : $names['curricula'][(int) $key] ?? null,
            ] + $sum)
            ->sortByDesc('teachers')
            ->values();

        $bySubject = $this->sumBy($teachers, fn ($t) => $this->keys($subjects, $t->id), $stats)
            ->map(fn (array $sum, string $key) => [
                'subjectId' => $key === '' ? null : (int) $key,
                'subject' => $key === '' ? null : $names['subjects'][(int) $key] ?? null,
            ] + $sum)
            ->sortByDesc('teachers')
            ->values();

        $byType = $this->sumBy($teachers, fn ($t) => [$t->teacher_type], $stats)
            ->map(fn (array $sum, string $key) => ['teacherType' => $key] + $sum)
            ->sortBy(fn (array $row) => array_search($row['teacherType'], self::TEACHER_TYPES, true))
            ->values();

        $byStatus = $this->sumBy($teachers, fn ($t) => [$t->status], $stats)
            ->map(fn (array $sum, string $key) => ['status' => $key] + $sum)
            ->sortBy(fn (array $row) => array_search($row['status'], self::STATUSES, true))
            ->values();

        return [
            'totals' => $this->sum($teachers, $stats) + [
                'withoutLocation' => $teachers->whereNull('country_id')->count(),
            ],
            'byLocation' => $byLocation->all(),
            'byCurriculum' => $byCurriculum->all(),
            'bySubject' => $bySubject->all(),
            'byType' => $byType->all(),
            'byStatus' => $byStatus->all(),
            'matrix' => $this->matrix(
                $teachers,
                $byLocation,
                $byCurriculum->map(fn (array $c) => ['curriculumId' => $c['curriculumId'], 'curriculum' => $c['curriculum'], 'value' => (string) $c['curriculumId']]),
                fn ($t) => $this->keys($curricula, $t->id),
            ),
            'subjectMatrix' => $this->matrix(
                $teachers,
                $byLocation,
                $bySubject->map(fn (array $s) => ['subjectId' => $s['subjectId'], 'subject' => $s['subject'], 'value' => (string) $s['subjectId']]),
                fn ($t) => $this->keys($subjects, $t->id),
            ),
        ];
    }

    /** قائمة المعلمين ضمن نفس الفلاتر — لمراجعة/التواصل مع شريحة معيّنة */
    public function teachers(array $filters, int $perPage = 25): LengthAwarePaginator
    {
        $page = $this->teachersQuery($filters)->paginate($perPage);
        $stats = $this->salesStats($page->getCollection()->pluck('id'));

        return $page->through(fn (Teacher $t) => $this->teacherRow($t, $stats));
    }

    /** كل المعلمين ضمن الفلاتر بلا صفحات — للتصدير */
    public function allTeachers(array $filters): array
    {
        $teachers = $this->teachersQuery($filters)->get();
        $stats = $this->salesStats($teachers->pluck('id'));

        return $teachers->map(fn (Teacher $t) => $this->teacherRow($t, $stats))->all();
    }

    private function teachersQuery(array $filters): Builder
    {
        return $this->filtered($filters)
            ->orderByDesc('teachers.id')
            ->with([
                'user:id,name,email,phone',
                'country:id,name_ar',
                'curricula:id,name_ar',
                'subjects:id,name_ar',
            ]);
    }

    private function teacherRow(Teacher $t, Collection $stats): array
    {
        $s = $stats->get($t->id);

        return [
            'teacherId' => $t->id,
            'slug' => $t->slug,
            'name' => $t->user?->name,
            'email' => $t->user?->email,
            'phone' => $t->user?->phone,
            'country' => $t->country?->name_ar,
            'city' => $t->city,
            'teacherType' => $t->teacher_type,
            'status' => $t->status,
            'curricula' => $t->curricula->pluck('name_ar')->sort()->values()->all(),
            'subjects' => $t->subjects->pluck('name_ar')->sort()->values()->all(),
            'registeredAt' => $t->created_at?->copy()->setTimezone(StudentsReportService::REPORT_TIMEZONE)->toDateString(),
            'isSelling' => (bool) ($s['selling'] ?? false),
            'isTeaching' => (bool) ($s['running'] ?? false),
            'students' => count($s['students'] ?? []),
            'revenue' => round((float) ($s['revenue'] ?? 0), 2),
        ];
    }

    /**
     * مبيعات كل معلم: حجوزات باقاته واشتراكات دوراته المدفوعة — استعلامان لكل المعلمين المطلوبين.
     *
     * @return Collection<int, array{selling: bool, running: bool, revenue: float, students: array<int, true>}>
     */
    private function salesStats(Collection $teacherIds): Collection
    {
        if ($teacherIds->isEmpty()) {
            return collect();
        }

        [$running, $runningBindings] = StudentsLocationReportService::runningCondition('bookings');
        $runningEnrollment = "'".implode("','", self::RUNNING_ENROLLMENT_STATUSES)."'";

        $bookings = DB::table('bookings')
            ->whereIn('teacher_id', $teacherIds)
            ->whereIn('status', self::PAID_BOOKING_STATUSES)
            ->whereNull('deleted_at')
            ->select('teacher_id', 'student_id', 'amount_paid')
            ->selectRaw("CASE WHEN {$running} THEN 1 ELSE 0 END as running", $runningBindings);

        $enrollments = DB::table('enrollments')
            ->whereIn('teacher_id', $teacherIds)
            ->whereIn('status', self::PAID_ENROLLMENT_STATUSES)
            ->whereNull('deleted_at')
            ->select('teacher_id', 'student_id', 'amount_paid')
            ->selectRaw("CASE WHEN status IN ({$runningEnrollment}) AND amount_paid > 0 THEN 1 ELSE 0 END as running");

        return $bookings->unionAll($enrollments)->get()
            ->groupBy('teacher_id')
            ->map(fn (Collection $rows) => [
                'selling' => $rows->contains(fn ($r) => $r->amount_paid > 0),
                'running' => $rows->contains(fn ($r) => (bool) $r->running),
                'revenue' => (float) $rows->sum('amount_paid'),
                'students' => $rows->filter(fn ($r) => $r->amount_paid > 0)->mapWithKeys(fn ($r) => [$r->student_id => true])->all(),
            ]);
    }

    /** @return Collection<int, array<int, string>> [teacher_id => مفاتيح العلاقة نصاً] */
    private function pivot(string $table, string $column, Collection $teacherIds): Collection
    {
        if ($teacherIds->isEmpty()) {
            return collect();
        }

        return DB::table($table)
            ->whereIn('teacher_id', $teacherIds)
            ->get(['teacher_id', $column])
            ->groupBy('teacher_id')
            ->map(fn (Collection $rows) => $rows->pluck($column)->map(fn ($id) => (string) $id)->all());
    }

    /** مفاتيح المعلم في علاقة متعددة — '' لمن لا منهج/مادة له، فيظهر في صف "بدون" */
    private function keys(Collection $pivot, int $teacherId): array
    {
        return $pivot->get($teacherId) ?: [''];
    }

    private function filtered(array $filters): Builder
    {
        $dayStart = fn (string $date) => Carbon::parse($date, StudentsReportService::REPORT_TIMEZONE)->startOfDay()->setTimezone(config('app.timezone'));

        return Teacher::query()
            ->when($filters['country_id'] ?? null, fn ($q, $id) => $id === self::NO_LOCATION
                ? $q->whereNull('teachers.country_id')
                : $q->where('teachers.country_id', $id))
            ->when($filters['curriculum_id'] ?? null, fn ($q, $id) => $q->whereHas('curricula', fn ($c) => $c->where('curricula.id', $id)))
            ->when($filters['subject_id'] ?? null, fn ($q, $id) => $q->whereHas('subjects', fn ($s) => $s->where('subjects.id', $id)))
            ->when($filters['teacher_type'] ?? null, fn ($q, $type) => $q->where('teachers.teacher_type', $type))
            ->when($filters['status'] ?? null, fn ($q, $status) => $q->where('teachers.status', $status))
            ->when($filters['from'] ?? null, fn ($q, $from) => $q->where('teachers.created_at', '>=', $dayStart($from)))
            ->when($filters['to'] ?? null, fn ($q, $to) => $q->where('teachers.created_at', '<', $dayStart($to)->addDay()));
    }

    /**
     * مصفوفة الدولة × (منهج/مادة): صف لكل دولة، وعمود لكل قيمة لها معلمون ضمن الفلاتر.
     * $keysOf يعطي مفاتيح المعلم (قيم value للأعمدة)؛ total عدد معلمي الدولة كلها.
     */
    private function matrix(Collection $teachers, Collection $byLocation, Collection $columns, callable $keysOf): array
    {
        $byCountry = $teachers->groupBy(fn ($t) => (string) $t->country_id);

        $rows = $byLocation->map(function (array $location) use ($byCountry, $columns, $keysOf) {
            $counts = $byCountry->get((string) $location['countryId'], collect())
                ->flatMap($keysOf)
                ->countBy();

            return [
                'countryId' => $location['countryId'],
                'country' => $location['country'],
                'counts' => $columns->map(fn (array $col) => (int) ($counts[$col['value']] ?? 0))->all(),
                'total' => $location['teachers'],
            ];
        });

        return ['columns' => $columns->values()->all(), 'rows' => $rows->values()->all()];
    }

    /** $keys يعطي مفاتيح المجموعات للمعلم (أكثر من واحد في العلاقات المتعددة) */
    private function sumBy(Collection $teachers, callable $keys, Collection $stats): Collection
    {
        return $teachers
            ->flatMap(fn ($t) => array_map(fn ($key) => [$key, $t], $keys($t)))
            ->groupBy(fn (array $pair) => (string) $pair[0])
            ->map(fn (Collection $pairs) => $this->sum($pairs->pluck(1), $stats));
    }

    private function sum(Collection $teachers, Collection $stats): array
    {
        $rows = $teachers->map(fn ($t) => $stats->get($t->id))->filter();
        $count = $teachers->count();
        $selling = $rows->where('selling', true)->count();

        return [
            'teachers' => $count,
            'selling' => $selling,
            'running' => $rows->where('running', true)->count(),
            'students' => count(array_replace([], ...$rows->pluck('students')->values()->all())),
            'revenue' => round((float) $rows->sum('revenue'), 2),
            'conversionRate' => $count ? round($selling / $count * 100, 1) : 0,
        ];
    }

    private function names(): array
    {
        return [
            'countries' => Country::query()->pluck('name_ar', 'id')->all(),
            'curricula' => Curriculum::query()->pluck('name_ar', 'id')->all(),
            'subjects' => Subject::query()->pluck('name_ar', 'id')->all(),
        ];
    }
}
