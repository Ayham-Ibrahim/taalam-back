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
 * ومناهجه ومواده اتحادُ ما في ملفه (teacher_curriculum / teacher_subject) وما في باقاته ودوراته
 * المعتمدة (package_curriculum / course_curriculum، وsubject_id فيهما). وهي متعددة، فالمعلم يُعد في كل منهج/مادة له، ومجموع تلك الصفوف لا يساوي عدد المعلمين.
 * أرقام صف المنهج/المادة أرقام معلميه الكلية.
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

    /** الباقات/الدورات المعتمدة — مصدر مناهج المعلم ومواده مع ملفه */
    private const APPROVED_PACKAGE_STATUSES = ['active', 'full'];

    private const APPROVED_COURSE_STATUSES = ['active', 'full', 'in_progress', 'completed'];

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
        $curricula = $this->offeredCurricula($ids);
        $subjects = $this->offeredSubjects($ids);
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
        $offers = $this->offers($page->getCollection()->pluck('id'));

        return $page->through(fn (Teacher $t) => $this->teacherRow($t, $offers));
    }

    /** كل المعلمين ضمن الفلاتر بلا صفحات — للتصدير */
    public function allTeachers(array $filters): array
    {
        $teachers = $this->teachersQuery($filters)->get();
        $offers = $this->offers($teachers->pluck('id'));

        return $teachers->map(fn (Teacher $t) => $this->teacherRow($t, $offers))->all();
    }

    private function teachersQuery(array $filters): Builder
    {
        return $this->filtered($filters)
            ->orderByDesc('teachers.id')
            ->with([
                'user:id,name,email,phone',
                'country:id,name_ar',
            ]);
    }

    /** مبيعات المعلمين ومناهجهم وموادهم من باقاتهم/دوراتهم المعتمدة — لصفوف قائمة المعلمين */
    private function offers(Collection $teacherIds): array
    {
        return [
            'stats' => $this->salesStats($teacherIds),
            'curricula' => $this->offeredCurricula($teacherIds),
            'subjects' => $this->offeredSubjects($teacherIds),
            'names' => $this->names(),
        ];
    }

    private function teacherRow(Teacher $t, array $offers): array
    {
        $s = $offers['stats']->get($t->id);
        $labels = fn (string $relation) => collect($offers[$relation]->get($t->id, []))
            ->map(fn ($id) => $offers['names'][$relation][(int) $id] ?? null)
            ->filter()->sort()->values()->all();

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
            'curricula' => $labels('curricula'),
            'subjects' => $labels('subjects'),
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

    /**
     * مناهج المعلم: ما في باقاته ودوراته المعتمدة مع ما في ملفه (teacher_curriculum).
     *
     * @return Collection<int, array<int, string>> [teacher_id => معرّفات المناهج نصاً]
     */
    private function offeredCurricula(Collection $teacherIds): Collection
    {
        if ($teacherIds->isEmpty()) {
            return collect();
        }

        $packages = DB::table('package_curriculum')
            ->join('packages', 'packages.id', '=', 'package_curriculum.package_id')
            ->whereIn('packages.teacher_id', $teacherIds)
            ->whereIn('packages.status', self::APPROVED_PACKAGE_STATUSES)
            ->whereNull('packages.deleted_at')
            ->select('packages.teacher_id', 'package_curriculum.curriculum_id');

        $courses = DB::table('course_curriculum')
            ->join('courses', 'courses.id', '=', 'course_curriculum.course_id')
            ->whereIn('courses.teacher_id', $teacherIds)
            ->whereIn('courses.status', self::APPROVED_COURSE_STATUSES)
            ->whereNull('courses.deleted_at')
            ->select('courses.teacher_id', 'course_curriculum.curriculum_id');

        return $this->withProfile($packages->union($courses)->get(), 'teacher_curriculum', 'curriculum_id', $teacherIds);
    }

    /**
     * مواد المعلم: subject_id في باقاته ودوراته المعتمدة مع ما في ملفه (teacher_subject).
     *
     * @return Collection<int, array<int, string>> [teacher_id => معرّفات المواد نصاً]
     */
    private function offeredSubjects(Collection $teacherIds): Collection
    {
        if ($teacherIds->isEmpty()) {
            return collect();
        }

        $packages = DB::table('packages')
            ->whereIn('teacher_id', $teacherIds)
            ->whereIn('status', self::APPROVED_PACKAGE_STATUSES)
            ->whereNull('deleted_at')
            ->whereNotNull('subject_id')
            ->select('teacher_id', 'subject_id');

        $courses = DB::table('courses')
            ->whereIn('teacher_id', $teacherIds)
            ->whereIn('status', self::APPROVED_COURSE_STATUSES)
            ->whereNull('deleted_at')
            ->whereNotNull('subject_id')
            ->select('teacher_id', 'subject_id');

        return $this->withProfile($packages->union($courses)->get(), 'teacher_subject', 'subject_id', $teacherIds);
    }

    /**
     * يضيف لصفوف الباقات/الدورات صفوفَ ملف المعلم من جدول الربط $table — اتحاد بلا تكرار.
     *
     * @return Collection<int, array<int, string>> [teacher_id => المعرّفات نصاً]
     */
    private function withProfile(Collection $offered, string $table, string $column, Collection $teacherIds): Collection
    {
        $profile = DB::table($table)
            ->whereIn('teacher_id', $teacherIds)
            ->get(['teacher_id', $column]);

        return $offered->concat($profile)
            ->groupBy('teacher_id')
            ->map(fn (Collection $rows) => $rows->pluck($column)->map(fn ($id) => (string) $id)->unique()->values()->all());
    }

    /** للمعلم باقة/دورة معتمدة يحقق منهجها $curricula */
    private function offersCurriculum(Builder $q, callable $curricula): Builder
    {
        return $q->where(fn ($w) => $w
            ->whereHas('packages', fn ($p) => $p->whereIn('packages.status', self::APPROVED_PACKAGE_STATUSES)->whereHas('curricula', $curricula))
            ->orWhereHas('courses', fn ($c) => $c->whereIn('courses.status', self::APPROVED_COURSE_STATUSES)->whereHas('curricula', $curricula)));
    }

    /** للمعلم باقة/دورة معتمدة مادتها $subjectId */
    private function offersSubject(Builder $q, int $subjectId): Builder
    {
        return $q->where(fn ($w) => $w
            ->whereHas('packages', fn ($p) => $p->whereIn('packages.status', self::APPROVED_PACKAGE_STATUSES)->where('packages.subject_id', $subjectId))
            ->orWhereHas('courses', fn ($c) => $c->whereIn('courses.status', self::APPROVED_COURSE_STATUSES)->where('courses.subject_id', $subjectId)));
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
            // نفس قاعدة offeredCurricula/offeredSubjects: في ملفه أو في باقاته/دوراته المعتمدة
            ->when($filters['curriculum_id'] ?? null, fn ($q, $id) => $q->where(fn ($w) => $w
                ->whereHas('curricula', fn ($c) => $c->where('curricula.id', $id))
                ->orWhere(fn ($o) => $this->offersCurriculum($o, fn ($c) => $c->where('curricula.id', $id)))))
            ->when($filters['subject_id'] ?? null, fn ($q, $id) => $q->where(fn ($w) => $w
                ->whereHas('subjects', fn ($s) => $s->where('subjects.id', $id))
                ->orWhere(fn ($o) => $this->offersSubject($o, (int) $id))))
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
