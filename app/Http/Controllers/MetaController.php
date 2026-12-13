<?php

namespace App\Http\Controllers;

use App\Models\Booking;
use App\Models\ClassSession;
use App\Models\CourseField;
use App\Models\Curriculum;
use App\Models\Language;
use App\Models\Major;
use App\Models\Package;
use App\Models\Stage;
use App\Models\Student;
use App\Models\Subject;
use App\Models\Teacher;
use App\Services\PackageAvailabilityService;
use App\Services\SettingsService;
use App\Support\FuzzyNameMatcher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * إحصائيات وخيارات فلترة عامة للصفحة الرئيسية/البحث — بلا مصادقة عمداً،
 * بنفس منطق TeacherSearchController العام. مخبَّأة ساعة لأنها أرقام تجميعية
 * لا تتغير لحظياً.
 */
class MetaController extends Controller
{
    private const CACHE_TTL = 3600;

    /** قيم education_type على جداول subjects/stages (تختلف عن teacher_type: training مقابل training_center) */
    private const EDUCATION_TYPES = ['school', 'university', 'training'];

    /** كل نسخ كاش filters() — بلا نوع ('all') ولكل نوع تعليم؛ يمسحها TaxonomyController عند أي تعديل */
    public const FILTER_CACHE_SCOPES = ['all', 'school', 'university', 'training'];

    public static function filtersCacheKey(string $scope): string
    {
        return "meta:filters:v4:{$scope}";
    }

    public function stats()
    {
        $stats = Cache::remember('meta:stats', self::CACHE_TTL, function () {
            $avgRating = (float) Teacher::where('reviews_count', '>', 0)->avg('rating_avg');

            return [
                ['key' => 'rating', 'value' => round($avgRating, 1), 'label' => 'متوسط التقييم', 'icon' => 'star'],
                ['key' => 'students', 'value' => Student::count(), 'label' => 'طالب نشط', 'icon' => 'graduation'],
                ['key' => 'sessions', 'value' => ClassSession::where('status', 'completed')->count(), 'label' => 'جلسة مكتملة', 'icon' => 'book'],
                ['key' => 'teachers', 'value' => Teacher::where('status', 'verified')->count(), 'label' => 'معلم معتمد', 'icon' => 'users'],
            ];
        });

        return $this->success($stats);
    }

    /**
     * ?education_type=school|university|training يقصر المواد/المراحل/الصفوف على
     * نوع التعليم المطلوب — تستخدمه صفحات "أنواع التعليم" المخصّصة كي لا تعرض
     * قائمة "المادة" مثلاً مواد جامعية داخل صفحة التعليم المدرسي. المناهج
     * واللغات ونطاق السعر تبقى عامة لأنها غير مرتبطة بعمود education_type.
     * بلا الباراميتر: السلوك القديم تماماً (كل القوائم) — متوافق رجعياً.
     */
    public function filters(Request $request)
    {
        $eduType = $request->query('education_type');
        $eduType = in_array($eduType, self::EDUCATION_TYPES, true) ? $eduType : null;

        $filters = Cache::remember(self::filtersCacheKey($eduType ?? 'all'), self::CACHE_TTL, function () use ($eduType) {
            $grades = $eduType === 'school' || $eduType === null ? range(1, 12) : [];

            // صفوف كل مرحلة من نطاقها المحدَّد (grade_from..grade_to) — تستخدمها
            // الواجهة لجعل قائمة "الصف" تابعة للمرحلة المختارة (الإعدادية 7–9
            // فقط مثلاً). مرحلة بلا نطاق لا تظهر هنا فتعود الواجهة للقائمة الكاملة.
            $stageGrades = Stage::where('is_active', true)
                ->whereNotNull('grade_from')->whereNotNull('grade_to')
                ->get(['id', 'grade_from', 'grade_to'])
                ->mapWithKeys(fn ($s) => [$s->id => array_map('strval', range($s->grade_from, $s->grade_to))])
                ->all();

            return [
                'educationType' => $eduType,
                'levels' => [
                    ['value' => 'school', 'label' => 'مدرسي'],
                    ['value' => 'university', 'label' => 'جامعي'],
                    ['value' => 'training', 'label' => 'دورات تدريبية'],
                ],
                'grades' => collect($grades)->map(fn ($g) => ['value' => (string) $g, 'label' => "الصف {$g}"])->all(),
                'subjects' => Subject::where('is_active', true)
                    ->when($eduType, fn ($q) => $q->where('education_type', $eduType))
                    ->orderBy('sort_order')->get(['id', 'name_ar'])
                    ->map(fn ($s) => ['value' => $s->id, 'label' => $s->name_ar])->all(),
                'stages' => Stage::where('is_active', true)
                    ->when($eduType, fn ($q) => $q->where('education_type', $eduType))
                    ->orderBy('sort_order')->get(['id', 'name_ar'])
                    ->map(fn ($s) => ['value' => $s->id, 'label' => $s->name_ar])->all(),
                'stageGrades' => (object) $stageGrades,
                // التخصصات للجامعي فقط، ومجالات الدورات للتدريبي فقط
                'majors' => in_array($eduType, ['university', null], true)
                    ? Major::where('is_active', true)->orderBy('name_ar')->get(['id', 'name_ar'])
                        ->map(fn ($m) => ['value' => $m->id, 'label' => $m->name_ar])->all()
                    : [],
                'courseFields' => in_array($eduType, ['training', null], true)
                    ? CourseField::where('is_active', true)->orderBy('sort_order')->get(['id', 'name_ar'])
                        ->map(fn ($f) => ['value' => $f->id, 'label' => $f->name_ar])->all()
                    : [],
                'languages' => Language::where('is_active', true)->get(['id', 'name_ar'])
                    ->map(fn ($l) => ['value' => $l->id, 'label' => $l->name_ar])->all(),
                'curricula' => Curriculum::where('is_active', true)->orderBy('sort_order')->get(['id', 'name_ar'])
                    ->map(fn ($c) => ['value' => $c->id, 'label' => $c->name_ar])->all(),
                'priceRange' => [
                    'min' => (int) (Package::where('status', 'active')->publicAudience()->min('student_price') ?? 50),
                    'max' => (int) (Package::where('status', 'active')->publicAudience()->max('student_price') ?? 550),
                ],
            ];
        });

        return $this->success($filters);
    }

    /**
     * البريد والعنوان الرسميان يُعدَّلان من إعدادات الأدمن (contact_email/contact_address)
     * بدل أن يكونا hardcoded بالفرونت إند — تستهلكه صفحة تواصل معنا، الفوتر، وJSON-LD.
     * بلا طبقة تخبئة إضافية هنا عمداً: SettingsService::all() مخبَّأة أصلاً ومُفرَّغة
     * تلقائياً عند أي تعديل من الأدمن (Cache::forget('settings:all'))، فتخبئة ثانية هنا
     * كانت ستُبقي القيمة القديمة ظاهرة للزوار حتى ساعة كاملة بعد كل تعديل.
     */
    public function contactInfo(SettingsService $settings)
    {
        return $this->success([
            'email' => $settings->get('contact_email'),
            'address' => $settings->get('contact_address'),
        ]);
    }

    /**
     * مدة تبديل صور قسم الهيرو بالصفحة الرئيسية — قابلة للتعديل من إعدادات
     * الأدمن (hero_slide_interval_seconds، مجموعة "content")، بلا مصادقة
     * عمداً لأنها تُستهلَك من الصفحة الرئيسية العامة.
     */
    public function heroSettings(SettingsService $settings)
    {
        return $this->success([
            'slideIntervalSeconds' => $settings->get('hero_slide_interval_seconds', 8),
        ]);
    }

    /**
     * قواعد مواعيد الحجز (مهلة التحضير والمدى) — تحجب الواجهة بها الأوقات القريبة حيث لا تعتمد
     * على available-slots (تمديد المعلم لطالبه، وتمديد باقة معطّلة يرفضها ذاك المسار). الفحص
     * الملزم يبقى في PackageAvailabilityService::assertWithinBookingWindow.
     */
    public function bookingRules(PackageAvailabilityService $availability)
    {
        return $this->success([
            'min_notice_hours' => round($availability->minNoticeMinutes() / 60, 1),
            'max_advance_days' => $availability->maxAdvanceDays(),
        ]);
    }

    /**
     * المواد الأكثر طلباً فعلياً — عدد الطلاب الفريدين المشتركين باقات تلك
     * المادة (نفس منطق TeacherSearchController::featured لكن مجمَّعاً بالمادة
     * لا بالمعلم). يستخدمه ويدجت "اختيار سريع للمواد" بالهيرو — تلقائي
     * بالكامل، بلا اختيار يدوي من الأدمن.
     */
    public function topSubjects(Request $request)
    {
        $limit = min(8, max(1, $request->integer('limit', 4)));

        $subjects = Cache::remember("meta:top-subjects:{$limit}", self::CACHE_TTL, function () use ($limit) {
            $subjectCounts = Booking::query()
                ->join('packages', 'packages.id', '=', 'bookings.package_id')
                ->whereIn('bookings.status', ['confirmed', 'active', 'completed'])
                ->whereNotNull('bookings.student_id')
                ->whereNotNull('packages.subject_id')
                ->selectRaw('packages.subject_id, COUNT(DISTINCT bookings.student_id) as student_count')
                ->groupBy('packages.subject_id');

            return Subject::query()
                ->where('subjects.is_active', true)
                ->joinSub($subjectCounts, 'subs', 'subs.subject_id', '=', 'subjects.id')
                ->orderByDesc('subs.student_count')
                ->limit($limit)
                ->get(['subjects.id', 'subjects.name_ar'])
                ->map(fn (Subject $s) => ['id' => $s->id, 'name' => $s->name_ar]);
        });

        return $this->success($subjects);
    }

    /**
     * اقتراحات صندوق بحث الهيرو: بلا نص مكتوب (q فاضي) تُرجَع العناصر الأكثر
     * شيوعاً فعلياً (مناهج/مواد/معلمون بعدد الطلاب الفريدين المشتركين)، ومع
     * كتابة أي حرف تُرجَع مطابقات فورية (LIKE) لكل فئة بدل القائمة الشائعة.
     * بلا مصادقة عمداً، ومخبَّأة ساعة فقط لوضع "بلا نص" (الشائع لا يتغيّر
     * لحظياً)؛ وضع البحث الفعلي غير مخبَّأ لأن الاستعلام يتغيّر كل ضغطة مفتاح.
     */
    public function searchSuggestions(Request $request)
    {
        $limit = min(8, max(1, $request->integer('limit', 5)));
        $q = trim(mb_substr((string) $request->query('q', ''), 0, 60));

        $suggestions = $q === ''
            ? $this->popularSearchSuggestions($limit)
            : $this->matchingSearchSuggestions($q, $limit);

        return $this->success($suggestions);
    }

    private function popularSearchSuggestions(int $limit): array
    {
        return Cache::remember("meta:search-suggestions:popular:{$limit}", self::CACHE_TTL, function () use ($limit) {
            $curriculumCounts = Booking::query()
                ->join('packages', 'packages.id', '=', 'bookings.package_id')
                ->join('package_curriculum', 'package_curriculum.package_id', '=', 'packages.id')
                ->whereIn('bookings.status', ['confirmed', 'active', 'completed'])
                ->whereNotNull('bookings.student_id')
                ->selectRaw('package_curriculum.curriculum_id, COUNT(DISTINCT bookings.student_id) as student_count')
                ->groupBy('package_curriculum.curriculum_id');

            $curricula = Curriculum::query()
                ->where('is_active', true)
                ->joinSub($curriculumCounts, 'cc', 'cc.curriculum_id', '=', 'curricula.id')
                ->orderByDesc('cc.student_count')
                ->limit($limit)
                ->get(['curricula.id', 'curricula.name_ar'])
                ->map(fn (Curriculum $c) => $this->formatCurriculumSuggestion($c));

            $subjectCounts = Booking::query()
                ->join('packages', 'packages.id', '=', 'bookings.package_id')
                ->whereIn('bookings.status', ['confirmed', 'active', 'completed'])
                ->whereNotNull('bookings.student_id')
                ->whereNotNull('packages.subject_id')
                ->selectRaw('packages.subject_id, COUNT(DISTINCT bookings.student_id) as student_count')
                ->groupBy('packages.subject_id');

            $subjects = Subject::query()
                ->where('subjects.is_active', true)
                ->joinSub($subjectCounts, 'subs', 'subs.subject_id', '=', 'subjects.id')
                ->orderByDesc('subs.student_count')
                ->limit($limit)
                ->get(['subjects.id', 'subjects.name_ar'])
                ->map(fn (Subject $s) => $this->formatSubjectSuggestion($s));

            $subscriptionCounts = Booking::query()
                ->whereIn('status', ['confirmed', 'active', 'completed'])
                ->whereNotNull('student_id')
                ->selectRaw('teacher_id, COUNT(DISTINCT student_id) as student_count')
                ->groupBy('teacher_id');

            $teachers = Teacher::query()
                ->join('users', 'users.id', '=', 'teachers.user_id')
                ->where('teachers.status', 'verified')
                ->joinSub($subscriptionCounts, 'subs', 'subs.teacher_id', '=', 'teachers.id')
                ->orderByDesc('subs.student_count')
                ->limit($limit)
                ->get(['teachers.id', 'teachers.slug', 'users.name as teacher_name', 'users.avatar_thumb_path'])
                ->map(fn (Teacher $t) => $this->formatTeacherSuggestion($t->id, $t->slug, $t->teacher_name, $t->avatar_thumb_path));

            return $curricula->concat($subjects)->concat($teachers)->values()->all();
        });
    }

    /**
     * بحث فوري حرفاً بحرف — مطابقة LIKE بسيطة (بأي مكان بالكلمة) على
     * المناهج/المواد/المعلمين، غير الفعّال/غير الموثَّق مستثنى دائماً.
     */
    private function matchingSearchSuggestions(string $q, int $limit): array
    {
        $detected = $this->detectCategoryKeyword($q);
        if ($detected !== null) {
            [$category, $term] = $detected;

            return $this->categorySearchSuggestions($category, $limit, $term);
        }

        $curricula = $this->searchByFuzzyName(Curriculum::class, 'name_ar', $q, $limit)
            ->map(fn (Curriculum $c) => $this->formatCurriculumSuggestion($c));

        $subjects = $this->searchByFuzzyName(Subject::class, 'name_ar', $q, $limit)
            ->map(fn (Subject $s) => $this->formatSubjectSuggestion($s));

        $teachers = $this->fuzzyMatchTeachers($q, $limit)
            ->map(fn (Teacher $t) => $this->formatTeacherSuggestion($t->id, $t->slug, $t->teacher_name, $t->avatar_thumb_path));

        return $curricula->concat($subjects)->concat($teachers)->values()->all();
    }

    /**
     * كلمات مفتاحية عامة (منهج/مادة/معلم/مركز) لا تطابق أي اسم فعلياً
     * بالداتابيز (مثلاً المنهج "أمريكي" لا يحتوي كلمة "منهج" نفسها)، فمطابقة
     * LIKE النصية العادية ترجّع صفر نتائج لها. هون تُكتَشف هذه
     * الكلمة (لحالها، أو متبوعة بمصطلح زي "مادة الرياضيات"/"المنهج الأمريكي")
     * وتُستبدَل بعرض عناصر فئتها (مناهج/مواد/معلمين/مراكز) مباشرة، مفلترة
     * بالمصطلح التابع لو وُجد.
     *
     * @return array{0: string, 1: string}|null [الفئة, المصطلح التابع (قد يكون فارغاً)]
     */
    private function detectCategoryKeyword(string $q): ?array
    {
        $keywords = [
            'curriculum' => ['منهج', 'مناهج'],
            'subject' => ['مادة', 'مواد'],
            'grade' => ['صف', 'صفوف'],
            'teacher' => ['معلم', 'معلمين'],
            'center' => ['مركز', 'مراكز'],
        ];

        $trimmed = trim($q);

        foreach ($keywords as $category => $words) {
            foreach ($words as $word) {
                foreach ([$word, 'ال'.$word] as $variant) {
                    if ($trimmed === $variant) {
                        return [$category, ''];
                    }
                    if (str_starts_with($trimmed, $variant.' ')) {
                        return [$category, trim(mb_substr($trimmed, mb_strlen($variant.' ')))];
                    }
                }
            }
        }

        return null;
    }

    private function categorySearchSuggestions(string $category, int $limit, string $term = ''): array
    {
        if ($category === 'curriculum') {
            return ($term === ''
                ? Curriculum::query()->where('is_active', true)->orderBy('name_ar')->limit($limit)->get()
                : $this->searchByFuzzyName(Curriculum::class, 'name_ar', $term, $limit))
                ->map(fn (Curriculum $c) => $this->formatCurriculumSuggestion($c))->all();
        }

        if ($category === 'subject') {
            return ($term === ''
                ? Subject::query()->where('is_active', true)->orderBy('name_ar')->limit($limit)->get()
                : $this->searchByFuzzyName(Subject::class, 'name_ar', $term, $limit))
                ->map(fn (Subject $s) => $this->formatSubjectSuggestion($s))->all();
        }

        if ($category === 'grade') {
            return $this->gradeSuggestionsForTerm($term, $limit);
        }

        return $this->fuzzyMatchTeachers($term, $limit, $category)
            ->map(fn (Teacher $t) => $this->formatTeacherSuggestion($t->id, $t->slug, $t->teacher_name, $t->avatar_thumb_path, $category))
            ->all();
    }

    /**
     * مطابقة اسم متسامحة (همزات/تشكيل/خطأ حرف أو حرفين) عبر FuzzyNameMatcher —
     * نفس الآلية المستخدَمة لبحث المعلمين الرئيسي (TeacherSearchController)،
     * مطبَّقة هنا أيضاً على المناهج/المواد/المعلمين لاتّساق سلوك المطابقة
     * بكل الموقع. الجداول الثلاثة صغيرة (عشرات لمئات الصفوف)، فتسجيل/ترتيب
     * كل الصفوف بـPHP بدل استعلام قاعدة بيانات معقَّد بسيط وكافٍ.
     *
     * @param class-string<Curriculum|Subject> $modelClass
     */
    private function searchByFuzzyName(string $modelClass, string $column, string $q, int $limit)
    {
        return $modelClass::query()->where('is_active', true)->get()
            ->map(fn ($row) => ['row' => $row, 'score' => FuzzyNameMatcher::score($q, (string) $row->{$column})])
            ->filter(fn ($pair) => $pair['score'] !== null)
            ->sortBy(fn ($pair) => $pair['score'])
            ->take($limit)
            ->map(fn ($pair) => $pair['row'])
            ->values();
    }

    /** @param string|null $teacherType فلترة إضافية: 'teacher' (يستبعد المراكز) أو 'center' (مراكز فقط) أو null (الكل) */
    private function fuzzyMatchTeachers(string $q, int $limit, ?string $teacherType = null)
    {
        $rows = Teacher::query()
            ->join('users', 'users.id', '=', 'teachers.user_id')
            ->where('teachers.status', 'verified')
            ->when($teacherType === 'center', fn ($query) => $query->where('teachers.teacher_type', 'training_center'))
            ->when($teacherType === 'teacher', fn ($query) => $query->where('teachers.teacher_type', '!=', 'training_center'))
            ->get(['teachers.id', 'teachers.slug', 'users.name as teacher_name', 'users.avatar_thumb_path']);

        if ($q === '') {
            return $rows->sortBy('teacher_name')->take($limit)->values();
        }

        return $rows
            ->map(fn ($row) => ['row' => $row, 'score' => FuzzyNameMatcher::score($q, (string) $row->teacher_name)])
            ->filter(fn ($pair) => $pair['score'] !== null)
            ->sortBy(fn ($pair) => $pair['score'])
            ->take($limit)
            ->map(fn ($pair) => $pair['row'])
            ->values();
    }

    /** أسماء الصفوف الترتيبية (بلا "ال") لمطابقة "صف العاشر"/"صف عاشر" بالفئة grade */
    private const GRADE_ORDINALS = [
        1 => 'أول', 2 => 'ثاني', 3 => 'ثالث', 4 => 'رابع', 5 => 'خامس',
        6 => 'سادس', 7 => 'سابع', 8 => 'ثامن', 9 => 'تاسع', 10 => 'عاشر',
        11 => 'حادي عشر', 12 => 'ثاني عشر',
    ];

    /**
     * بلا مصطلح: كل الصفوف 1-12. برقم (عربي أو لاتيني) 1-12: الصف نفسه.
     * باسم ترتيبي ("العاشر"/"عاشر"، بتسامح FuzzyNameMatcher): أقرب الصفوف تطابقاً.
     */
    private function gradeSuggestionsForTerm(string $term, int $limit): array
    {
        if ($term === '') {
            return collect(range(1, 12))
                ->take($limit)
                ->map(fn (int $g) => $this->formatGradeSuggestion($g))
                ->all();
        }

        $digits = strtr($term, ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9']);
        if (is_numeric($digits) && (int) $digits >= 1 && (int) $digits <= 12) {
            return [$this->formatGradeSuggestion((int) $digits)];
        }

        $bare = str_starts_with($term, 'ال') ? mb_substr($term, 2) : $term;
        $wordCount = fn (string $s) => count(array_filter(explode(' ', trim($s))));

        return collect(self::GRADE_ORDINALS)
            ->map(function (string $ordinal, int $grade) use ($term, $bare, $wordCount) {
                // عدد كلمات المصطلح والترتيب لازم يتطابق، وإلا كلمة "عاشر" (صف 10)
                // بتطابق تقريبياً كلمة "عشر" جوّا "حادي عشر"/"ثاني عشر" (11/12)
                $scores = array_filter([
                    $wordCount($term) === $wordCount($ordinal) ? FuzzyNameMatcher::score($term, $ordinal) : null,
                    $bare !== $term && $wordCount($bare) === $wordCount($ordinal) ? FuzzyNameMatcher::score($bare, $ordinal) : null,
                ], fn ($s) => $s !== null);

                return ['grade' => $grade, 'score' => $scores === [] ? null : min($scores)];
            })
            ->filter(fn ($pair) => $pair['score'] !== null)
            ->sortBy(fn ($pair) => $pair['score'])
            ->take($limit)
            ->map(fn ($pair) => $this->formatGradeSuggestion($pair['grade']))
            ->values()
            ->all();
    }

    private function formatGradeSuggestion(int $grade): array
    {
        return [
            'type' => 'grade',
            'id' => $grade,
            'label' => "الصف {$grade}",
            'path' => "/search?grade={$grade}",
        ];
    }

    private function formatCurriculumSuggestion(Curriculum $curriculum): array
    {
        return [
            'type' => 'curriculum',
            'id' => $curriculum->id,
            'label' => $curriculum->name_ar,
            'path' => "/search?curriculum={$curriculum->id}",
        ];
    }

    private function formatSubjectSuggestion(Subject $subject): array
    {
        return [
            'type' => 'subject',
            'id' => $subject->id,
            'label' => $subject->name_ar,
            'path' => "/search?subject={$subject->id}",
        ];
    }

    private function formatTeacherSuggestion(int $id, ?string $slug, ?string $name, ?string $avatar, string $type = 'teacher'): array
    {
        return [
            'type' => $type,
            'id' => $id,
            'label' => $name,
            'avatar' => $avatar,
            'path' => '/teacher/'.($slug ?: $id),
        ];
    }
}
