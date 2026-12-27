<?php

namespace App\Http\Controllers;

use App\Http\Requests\Teacher\SearchTeachersRequest;
use App\Models\AvailabilitySlot;
use App\Models\Booking;
use App\Models\Course;
use App\Models\ClassSession;
use App\Models\CurriculumGradeSubject;
use App\Models\Enrollment;
use App\Models\Package;
use App\Models\Teacher;
use App\Support\CurriculumStageGrades;
use App\Support\FuzzyNameMatcher;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * بحث السوق العام — بلا auth عمداً. يعتمد على teachers(status, teacher_type)
 * لتضييق النتائج و teachers(ranking_score) للترتيب — كلا الفهرسين موجودان في
 * migration الملفات الشخصية. راجع ملخص M7 لتفصيل خطة EXPLAIN.
 */
class TeacherSearchController extends Controller
{
    public function index(SearchTeachersRequest $request)
    {
        $filters = $request->validated();
        $sort = $filters['sort'] ?? 'rating';
        $packageFilter = $this->packageFilter($filters);
        // طلب الليدر: تقليب عشوائي للترتيب بصفحة النتائج الأولى فقط، وفقط
        // حين لا يطبّق المستخدم أي فلتر فعلي (teacher_type ليس فلتراً هنا —
        // صفحات "أنواع التعليم" ترسله دائماً). الصفحة 2 فما فوق، أو أي فلتر
        // أو ترتيب مختار صراحةً (students/oldest)، يلغي التقليب فوراً.
        $hasActiveFilters = collect($filters)
            ->only(['subject_id', 'curriculum_id', 'stage_id', 'grade', 'language_id', 'major_id', 'course_field_id', 'min_rating', 'min_price', 'max_price', 'city', 'q'])
            ->filter(fn ($value) => $value !== null)
            ->isNotEmpty();
        $shuffle = $sort === 'rating' && ! $hasActiveFilters && $request->integer('page', 1) <= 1;

        $teachers = Teacher::query()
            ->select(['teachers.id', 'teachers.user_id', 'teachers.slug', 'teachers.teacher_type', 'teachers.bio', 'teachers.country_id', 'teachers.qualifications', 'teachers.experience_years', 'teachers.rating_avg', 'teachers.reviews_count', 'teachers.ranking_score', 'teachers.profile_completeness'])
            ->where('status', 'verified')
            // من لديه باقة تحقق الفلاتر أولاً دائماً، ثم من يطابق ملفه فقط — وداخل كل
            // مجموعة يسري ترتيب المستخدم. بالاستعلام نفسه كي يصح عبر الصفحات.
            ->when($packageFilter !== null, fn ($q) => $q
                ->withExists(['packages as has_matching_package' => $packageFilter])
                ->orderByDesc('has_matching_package'))
            ->when($filters['teacher_type'] ?? null, function ($q, $type) {
                if ($type !== 'training_center') {
                    return $q->where('teacher_type', $type);
                }

                // صفحة البحث عن المراكز التدريبية تعرض أيضاً المدرسين الجامعيين الذين
                // يقدّمون دورات تدريبية ظاهرة للطلاب فعلاً (منشورة وغير منتهية) — لا كل
                // مدرس جامعي، فمن ليس له دورة لا مكان له بنتائج الدورات.
                $q->where(fn ($tq) => $tq->where('teacher_type', 'training_center')
                    ->orWhere(fn ($uq) => $uq->where('teacher_type', 'university')
                        ->whereHas('courses', fn ($cq) => $cq->whereIn('status', Course::PUBLIC_STATUSES)->notEnded())));
            })
            ->when($filters['city'] ?? null, fn ($q, $city) => $q->where('city', $city))
            // مطابقة متسامحة مع خطأ حرف أو حرفين (FuzzyNameMatcher) — تُحسب بـPHP على
            // أسماء المعلمين الموثَّقين (عددهم محدود)، والأقرب للمكتوب أولاً ثم ترتيب المستخدم
            ->when($filters['q'] ?? null, function ($q, $search) {
                $scores = $this->nameMatchScores($search);
                $q->whereIn('teachers.id', $scores->keys());

                $buckets = $scores->groupBy(fn ($score) => $score, preserveKeys: true)->sortKeys();
                if ($buckets->count() > 1) {
                    $cases = $buckets->map(fn ($ids) => 'WHEN teachers.id IN ('.implode(',', array_map('intval', $ids->keys()->all())).') THEN ?');
                    $q->orderByRaw('CASE '.$cases->implode(' ').' END', $buckets->keys()->all());
                }
            })
            ->when($filters['min_rating'] ?? null, fn ($q, $rating) => $q->where('rating_avg', '>=', $rating))
            // فلاتر الباقة (مادة/منهج/مرحلة/صف/سعر): باقة واحدة تحققها كلها، أو — بعدها
            // بالترتيب — ملف المعلم (راجع packageFilter وprofileMatches)
            ->when($packageFilter !== null, fn ($q) => $q->where(function ($match) use ($packageFilter, $filters) {
                $match->whereHas('packages', $packageFilter);
                if ($this->profileCanMatch($filters)) {
                    $match->orWhere(fn ($profile) => $this->profileMatches($profile, $filters));
                }
            }))
            ->when($filters['language_id'] ?? null, function ($q, $languageId) {
                $q->whereHas('languages', fn ($lq) => $lq->where('languages.id', $languageId));
            })
            ->when($filters['major_id'] ?? null, function ($q, $majorId) {
                $q->whereHas('majors', fn ($mq) => $mq->where('majors.id', $majorId));
            })
            // مجال الدورة يُستنتَج من دورات المركز الظاهرة للطلاب فعلياً، لا من
            // حقل بالملف الشخصي — المركز قد يقدّم دورات بعدة مجالات. الدورة
            // المنتهية لا تُحتسَب (نظير bookable() للباقات).
            ->when($filters['course_field_id'] ?? null, function ($q, $fieldId) {
                $q->whereHas('courses', fn ($cq) => $cq->whereIn('status', Course::PUBLIC_STATUSES)
                    ->notEnded()
                    ->where('course_field_id', $fieldId));
            })
            ->with([
                'user:id,name,avatar_path,avatar_thumb_path',
                'subjects:id,name_ar',
                'curricula:id,name_ar',
                'languages:id,name_ar,code',
                'country:id,name_ar,code',
            ])
            // ترتيب النتائج — "rating" هو الافتراضي (معروض بالواجهة دائماً كخيار
            // مُحدَّد مسبقاً). "students" يحتاج عدّ الطلاب الفريدين الحقيقيين (حجز
            // مؤكد/قائم/مكتمل أو تسجيل دورة مؤكد/جارٍ/مكتمل — لا كل من بدأ طلباً
            // أُلغي أو لم يُدفَع) عبر LEFT JOIN subquery مجمَّعة مسبقاً — معلم بلا
            // أي اشتراك تُرتَّب قيمته NULL تلقائياً في آخر الترتيب التنازلي بلا حاجة لـCOALESCE.
            ->when($shuffle, fn ($q) => $q->inRandomOrder())
            ->when(! $shuffle && $sort === 'students', function ($q) {
                $unionQuery = Enrollment::query()
                    ->whereIn('status', ['confirmed', 'in_progress', 'completed'])
                    ->whereNotNull('student_id')
                    ->select('teacher_id', 'student_id')
                    ->unionAll(
                        Booking::query()
                            ->whereIn('status', ['confirmed', 'active', 'completed'])
                            ->whereNotNull('student_id')
                            ->select('teacher_id', 'student_id')
                    );

                $subscriptionCounts = DB::query()
                    ->fromSub($unionQuery, 'u')
                    ->select('teacher_id')
                    ->selectRaw('COUNT(DISTINCT student_id) as student_count')
                    ->groupBy('teacher_id');

                $q->leftJoinSub($subscriptionCounts, 'subs', 'subs.teacher_id', '=', 'teachers.id')
                    ->orderByDesc('subs.student_count');
            })
            ->when(! $shuffle && $sort === 'oldest', fn ($q) => $q->orderBy('teachers.created_at'))
            // تعادل بالتقييم (شائع جداً لمعلم جديد بلا مراجعات أصلاً، rating_avg=0 للجميع)
            // يُحسَم بـranking_score — نفس إشارة الجودة المركّبة (RankingService) يلي
            // تحل بالضبط مشكلة "معلم جديد بلا تقييمات" عبر اكتمال الملف وسرعة الرد، لا
            // مجرد ترتيبه الزمني بالتسجيل
            ->when(! $shuffle && $sort === 'rating', fn ($q) => $q->orderByDesc('teachers.rating_avg')->orderByDesc('teachers.reviews_count')->orderByDesc('teachers.ranking_score'))
            // كاسر تعادل ثابت — بدونه يعيد MySQL المتعادلين بترتيب غير محدد
            // فيتكرر نفس المعلم بين الصفحات ويختفي غيره. لا يُضاف مع التقليب
            // العشوائي (shuffle) كي لا يُبطل عشوائية RAND() بترتيب ثابت بعدها.
            ->when(! $shuffle, fn ($q) => $q->orderByDesc('teachers.id'))
            ->paginate($request->integer('per_page', 20));

        $this->attachSearchAttributes(collect($teachers->items()));

        // اسم خانة المادة (مثلاً "علوم متقدمة") لسياق الفلترة الحالية بالضبط —
        // يُحسَب مرة وحدة من فلتر البحث نفسه (مش لكل معلم/باقة على حدة، لأن
        // المعلم الواحد ممكن يكون عنده باقات بمواد/خانات مختلفة)، ويُعرض فوق
        // نتائج البحث كتوضيح لما تختار منهج+صف+مادة مصنَّفة ضمن خانة بديلة.
        $filterSlotLabel = ($filters['curriculum_id'] ?? null) && ($filters['subject_id'] ?? null) && ($filters['grade'] ?? null)
            ? CurriculumGradeSubject::labelFor((int) $filters['curriculum_id'], (int) $filters['subject_id'], [(int) $filters['grade']])
            : null;

        return $this->paginateWithData($teachers, ['filter_subject_slot_label_ar' => $filterSlotLabel]);
    }

    /**
     * شروط الباقة مجتمعة على باقة واحدة — لا EXISTS منفصلاً لكل فلتر، وإلا ظهر
     * معلم "رياضيات بريطاني" + "فيزياء أمريكي" بنتائج "رياضيات أمريكي"، أو معلم
     * باقتاه خارج نطاق السعر من الجهتين. null = لا فلتر باقة أصلاً.
     */
    private function packageFilter(array $filters): ?\Closure
    {
        $active = array_filter(
            array_intersect_key($filters, array_flip(['subject_id', 'curriculum_id', 'stage_id', 'grade', 'min_price', 'max_price'])),
            fn ($value) => $value !== null,
        );

        if ($active === []) {
            return null;
        }

        return fn ($q) => $q->bookable()->publicAudience()
            ->when(isset($active['subject_id']), fn ($pq) => $pq->where('packages.subject_id', $active['subject_id']))
            ->when(isset($active['curriculum_id']), fn ($pq) => $pq
                ->whereHas('curricula', fn ($cq) => $cq->where('curricula.id', $active['curriculum_id'])))
            // المرحلة من package_stage، لا من تصنيف المادة العام (subject_stage)
            ->when(isset($active['stage_id']), fn ($pq) => $pq
                ->whereHas('stages', fn ($sq) => $sq->where('stages.id', $active['stage_id'])))
            ->when(isset($active['grade']), fn ($pq) => $pq->whereJsonContains('packages.grades', (int) $active['grade']))
            ->when(isset($active['min_price']), fn ($pq) => $pq->where('packages.student_price', '>=', $active['min_price']))
            ->when(isset($active['max_price']), fn ($pq) => $pq->where('packages.student_price', '<=', $active['max_price']));
    }

    /**
     * الملف يُعلن المادة والمنهج فقط: بلا أحدهما لا شيء يُطابَق، وفلتر السعر لا
     * يحققه إلا باقة فعلية. الصف/المرحلة لا حقل لهما بالملف فلا يمنعان المطابقة.
     */
    private function profileCanMatch(array $filters): bool
    {
        return (isset($filters['subject_id']) || isset($filters['curriculum_id']))
            && ! isset($filters['min_price']) && ! isset($filters['max_price']);
    }

    private function profileMatches($query, array $filters): void
    {
        $query
            ->when($filters['subject_id'] ?? null, fn ($q, $id) => $q
                ->whereHas('subjects', fn ($sq) => $sq->where('subjects.id', $id)))
            ->when($filters['curriculum_id'] ?? null, fn ($q, $id) => $q
                ->whereHas('curricula', fn ($cq) => $cq->where('curricula.id', $id)));
    }

    /**
     * أعلى 4 معلمين فعلياً من حيث عدد الطلاب المشتركين بباقاتهم (حجوزات
     * مدفوعة/قائمة لا مجرد "ranking_score") — لقسم "أفضل المعلمين" بالصفحة
     * الرئيسية. معلم بلا أي اشتراك باقة فعلي لا يظهر هنا إطلاقاً.
     */
    public function featured()
    {
        $subscriptionCounts = Booking::query()
            ->whereIn('status', ['confirmed', 'active', 'completed'])
            ->whereNotNull('student_id')
            ->selectRaw('teacher_id, COUNT(DISTINCT student_id) as student_count')
            ->groupBy('teacher_id');

        $teachers = Teacher::query()
            ->select(['teachers.id', 'teachers.user_id', 'teachers.slug', 'teachers.teacher_type', 'teachers.bio', 'teachers.country_id', 'teachers.qualifications', 'teachers.experience_years', 'teachers.rating_avg', 'teachers.reviews_count', 'teachers.ranking_score', 'teachers.profile_completeness'])
            ->where('teachers.status', 'verified')
            ->joinSub($subscriptionCounts, 'subs', 'subs.teacher_id', '=', 'teachers.id')
            ->with([
                'user:id,name,avatar_path,avatar_thumb_path',
                'subjects:id,name_ar',
                'curricula:id,name_ar',
                'languages:id,name_ar,code',
                'country:id,name_ar,code',
            ])
            ->orderByDesc('subs.student_count')
            ->orderByDesc('teachers.ranking_score')
            ->orderByDesc('teachers.id')
            ->limit(4)
            ->get();

        $this->attachSearchAttributes($teachers);

        return $this->success($teachers);
    }

    /** @return Collection<int, int> teacher_id => درجة القرب (FuzzyNameMatcher::SCORE_*) */
    private function nameMatchScores(string $search): Collection
    {
        return Teacher::query()
            ->where('teachers.status', 'verified')
            ->join('users', 'users.id', '=', 'teachers.user_id')
            ->get(['teachers.id', 'users.name'])
            ->mapWithKeys(fn ($row) => [$row->id => FuzzyNameMatcher::score($search, (string) $row->name)])
            ->reject(fn ($score) => $score === null);
    }

    /**
     * بيانات إضافية مجمَّعة لكل صفحة (بلا N+1) بدل استدعاء TeacherService::getStats
     * الكامل لكل معلم على حدة: الجلسات المكتملة، المراحل الدراسية (من باقاته
     * الفعلية القابلة للحجز)، عدد الطلاب الفريدين، مدى السعر، وتوفّر اليوم.
     */
    private function attachSearchAttributes($teachers)
    {
        $teacherIds = $teachers->pluck('id');

        $completedCounts = ClassSession::whereIn('teacher_id', $teacherIds)
            ->where('status', 'completed')
            ->selectRaw('teacher_id, COUNT(*) as cnt')
            ->groupBy('teacher_id')
            ->pluck('cnt', 'teacher_id');

        $stagesByTeacher = Package::query()
            ->whereIn('teacher_id', $teacherIds)
            ->bookable()
            ->publicAudience()
            ->with(['stages:id,name_ar', 'curricula:id'])
            ->get(['id', 'teacher_id', 'grades'])
            ->groupBy('teacher_id')
            ->map(fn ($packages) => $packages->flatMap(fn ($p) => CurriculumStageGrades::displayStagesFor($p))->pluck('name_ar')->unique()->values());

        $priceRangeByTeacher = Package::query()
            ->whereIn('teacher_id', $teacherIds)
            ->bookable()
            ->publicAudience()
            ->selectRaw('teacher_id, MIN(student_price) as min_price, MAX(student_price) as max_price')
            ->groupBy('teacher_id')
            ->get()
            ->keyBy('teacher_id');

        $studentIdsByTeacher = Booking::whereIn('teacher_id', $teacherIds)
            ->whereNotNull('student_id')
            ->get(['teacher_id', 'student_id'])
            ->merge(Enrollment::whereIn('teacher_id', $teacherIds)->whereNotNull('student_id')->get(['teacher_id', 'student_id']))
            ->groupBy('teacher_id')
            ->map(fn ($rows) => $rows->pluck('student_id')->unique()->count());

        $availableTodayTeacherIds = AvailabilitySlot::whereIn('teacher_id', $teacherIds)
            ->where('day_of_week', now()->dayOfWeek)
            ->pluck('teacher_id')
            ->unique();

        foreach ($teachers as $teacher) {
            $teacher->setAttribute('completed_sessions', (int) ($completedCounts->get($teacher->id) ?? 0));
            $teacher->setAttribute('stages', $stagesByTeacher->get($teacher->id, collect())->values());
            $teacher->setAttribute('total_students', (int) ($studentIdsByTeacher->get($teacher->id) ?? 0));
            $priceRange = $priceRangeByTeacher->get($teacher->id);
            $teacher->setAttribute('min_price', $priceRange?->min_price);
            $teacher->setAttribute('max_price', $priceRange?->max_price);
            $teacher->setAttribute('available_today', $availableTodayTeacherIds->contains($teacher->id));
        }
    }
}
