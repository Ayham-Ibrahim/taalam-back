<?php

namespace App\Http\Controllers\Teacher;

use App\Exports\TeachersExport;
use App\Http\Controllers\Controller;
use App\Http\Requests\Teacher\AcceptInvitationRequest;
use App\Http\Requests\Teacher\AdminResetTeacherPasswordRequest;
use App\Http\Requests\Teacher\CreateTeacherAccountRequest;
use App\Http\Requests\Teacher\InviteTeacherRequest;
use App\Http\Requests\Teacher\RejectTeacherRequest;
use App\Http\Requests\Teacher\SuspendTeacherRequest;
use App\Http\Requests\Teacher\UpdateTeacherProfileRequest;
use App\Http\Requests\Teacher\UploadTeacherAvatarRequest;
use App\Http\Resources\Teacher\AdminTeacherResource;
use App\Http\Resources\Teacher\PublicTeacherResource;
use App\Http\Resources\Verification\BadgeAwardResource;
use App\Http\Resources\Verification\BadgeResource;
use App\Http\Resources\Verification\VerificationDocumentResource;
use App\Models\Badge;
use App\Models\Teacher;
use App\Services\AuthService;
use App\Services\TeacherService;
use App\Support\CurriculumStageGrades;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Facades\Excel;

class TeacherController extends Controller
{
    public function __construct(
        private readonly TeacherService $teacherService,
        private readonly AuthService $authService,
    ) {}

    public function index(Request $request)
    {
        $this->authorize('viewAny', Teacher::class);

        $teachers = $this->filteredQuery($request)
            ->with('user:id,name,email,phone')
            ->paginate($request->integer('per_page', 20));

        return $this->paginate($teachers->through(fn (Teacher $teacher) => new AdminTeacherResource($teacher)));
    }

    /** نفس قائمة index (بفلاترها) كملف Excel كامل بلا صفحات — بالأعمدة المختارة (columns[]) أو كلها */
    public function export(Request $request)
    {
        $this->authorize('viewAny', Teacher::class);

        $columns = $request->validate(TeachersExport::columns()->rules())['columns'] ?? null;

        return Excel::download(new TeachersExport($this->filteredQuery($request), $columns), 'teachers.xlsx');
    }

    /** الأعمدة المتاحة للتصدير — تعرضها الواجهة للاختيار */
    public function exportColumns()
    {
        $this->authorize('viewAny', Teacher::class);

        return $this->success(TeachersExport::columns()->options());
    }

    /** فلاتر صفحة إدارة المعلمين — مشتركة بين القائمة والتصدير كي يطابق الملف ما يراه الأدمن */
    private function filteredQuery(Request $request): Builder
    {
        return Teacher::query()
            ->when($request->filled('status'), fn ($q) => $this->applyStatusFilter($q, $request->string('status')->value()))
            ->when($request->filled('teacher_type'), fn ($q) => $q->where('teacher_type', $request->string('teacher_type')))
            ->when($request->filled('search'), function ($q) use ($request) {
                $search = $request->string('search');
                $q->whereHas('user', function ($userQuery) use ($search) {
                    $userQuery->where('name', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%");
                });
            })
            // has_real_reviews اختياري — نفس مُنتقي "التقييمات المميزة"، يستبعد
            // معلمين إلهم بس تقييمات مُستورَدة يدوياً (is_seeded) أو بلا تعليق
            // مكتوب — ما في شي قادر الأدمن يعرضه فعلياً بالقسم
            ->when(
                $request->boolean('has_real_reviews'),
                fn ($q) => $q->whereHas(
                    'reviews',
                    fn ($r) => $r->where('is_hidden', false)
                        ->where('is_seeded', false)
                        ->whereNotNull('comment')
                        ->where('comment', '!=', ''),
                ),
            )
            // sort اختياري — يُستخدم حالياً فقط من مُنتقي المعلم بمحرّر "التقييمات المميزة"
            // بالصفحة الرئيسية (الأعلى تقييماً/الأكثر تقييمات)؛ القائمة العادية تبقى latest()
            ->when(
                $request->filled('sort'),
                fn ($q) => match ($request->string('sort')->value()) {
                    'rating' => $q->orderByDesc('rating_avg')->orderByDesc('reviews_count'),
                    'reviews' => $q->orderByDesc('reviews_count')->orderByDesc('rating_avg'),
                    default => $q->latest(),
                },
                fn ($q) => $q->latest(),
            );
    }

    /**
     * الفرونت إند يعرض 4 حالات مبسّطة فقط (pending/verified/rejected/suspended)
     * تطابق AdminTeacherResource::displayStatus() تماماً — وليست القيم الخام
     * الخمس لعمود teachers.status. كان يُرسَل المفتاح المبسّط مباشرة كـ
     * where('status', ...) حرفياً، فلا يوجد أبداً صف بقيمة status='pending'
     * فعلياً في القاعدة (الخام هو active_unverified أو pending_verification) —
     * فيرجع فلتر "بانتظار المراجعة" صفر نتائج دائماً وبصمت تام (بلا أي خطأ).
     * نفس عطل ClassSessionController::applyStatusFilter السابق، بنفس الحل هنا.
     */
    private function applyStatusFilter($query, string $status)
    {
        if ($status === 'pending') {
            return $query->whereIn('status', ['active_unverified', 'pending_verification']);
        }

        return $query->where('status', $status);
    }

    public function store(InviteTeacherRequest $request)
    {
        $teacher = $this->teacherService->invite($request->validated(), $request->user());

        return $this->success($teacher, 'تم إرسال دعوة للمعلم بنجاح', 201);
    }

    /** بديل عن store/invite — الأدمن يضع كلمة المرور مباشرة بدل رابط دعوة (انظر TeacherService::createByAdmin) */
    public function createAccount(CreateTeacherAccountRequest $request)
    {
        $teacher = $this->teacherService->createByAdmin($request->validated(), $request->user());

        return $this->success($teacher, 'تم إنشاء حساب المعلم بنجاح', 201);
    }

    public function acceptInvitation(AcceptInvitationRequest $request)
    {
        $result = $this->teacherService->acceptInvitation(
            $request->validated('token'),
            $request->validated('password'),
            $request->validated('timezone'),
        );

        return $this->success($result, 'تم تفعيل الحساب بنجاح');
    }

    /**
     * عام بلا مصادقة عمداً (تصفح ملف معلم/مركز من صفحة البحث) — لذا لا نعتمد على
     * middleware auth:sanctum لحل المستخدم؛ نطلبه صراحةً كي يعمل للزائر وللمسجَّل
     * دخوله معاً. الزائر وأي مستخدم غير مالك/أدمن يريان فقط PublicTeacherResource
     * لمعلم موثّق؛ غير الموثّق غير موجود من منظورهما (404).
     */
    public function show(Request $request, Teacher $teacher)
    {
        $user = $request->user('sanctum');
        $isManager = $user && ($user->isAdmin() || $user->id === $teacher->user_id);

        if (! $isManager && ! $teacher->isVerified()) {
            abort(404);
        }

        $teacher->load([
            'user:id,name,avatar_path,timezone', 'subjects', 'curricula', 'languages', 'majors', 'videos', 'faqs',
            'experiences', 'activeBadgeAwards', 'availabilityTimes', 'country:id,name_ar,code',
        ]);
        // المراحل/الصفوف المعروضة (curriculum_stages) مُشتقّة من باقات المعلم
        // الفعلية القابلة للحجز — لا من تصنيف عام، ولا من باقات مسودة/معطّلة لا
        // يمكن لزائر حجزها أصلاً. نفس الحساب لمين عم يشوف الملف (زائر أو
        // أدمن/صاحب الحساب) كي ما يختلف المعروض حسب الصلاحية.
        $teacher->load(['packages' => fn ($q) => $q->bookable()->publicAudience()->with(['stages', 'curricula'])]);

        if ($isManager) {
            // الأحدث أولاً — قد يرفع المعلم أكثر من وثيقة لنفس النوع بعد رفض
            // سابق؛ الواجهة تعرض أول تطابق لكل نوع فقط، فيجب أن يكون الأحدث.
            $teacher->load([
                'user:id,name,email,phone,avatar_path,timezone',
                'verificationDocuments' => fn ($q) => $q->latest(),
            ]);
        }

        $teacher->setAttribute('stats', $this->teacherService->getStats($teacher));
        $teacher->setAttribute('curriculum_stages', CurriculumStageGrades::forTeacher($teacher));

        // الأدمن/صاحب الحساب يستلم النموذج الخام — الباقات حُمِّلت لحساب المراحل
        // فقط، وإبقاؤها يكشف للمعلم نسبة المنصة وعائدها (TeacherPackageResource يخفيهما).
        if ($isManager) {
            $teacher->unsetRelation('packages');
        }

        return $this->success($isManager ? $teacher : new PublicTeacherResource($teacher));
    }

    /**
     * لوحة إدارة الأدمن لتفاصيل معلم/مركز: شكل مُجمَّع مخصص (لا يشارك المسار
     * العام أعلاه، حتى لا يكسر teacherService.getTeacherById الذي يعتمد على
     * نموذج Teacher الخام لنفس المسار عند مشاهدة الأدمن/صاحب الحساب لملفه العام).
     */
    public function adminDetail(Teacher $teacher)
    {
        $this->authorize('view', $teacher);

        $teacher->load([
            'academicSupporter:id,teacher_id',
            'user:id,name,email,phone,avatar_path',
            'country:id,name_ar,code',
            // الأحدث أولاً — قد يرفع المعلم أكثر من وثيقة لنفس النوع بعد رفض
            // سابق؛ الواجهة تعرض أول تطابق لكل نوع فقط، فيجب أن يكون الأحدث.
            'verificationDocuments' => fn ($q) => $q->latest(),
            'badgeAwards.badge',
            'subjects',
            'curricula',
            'languages',
            'majors',
            'videos',
            'faqs',
            'experiences',
        ]);

        return $this->success([
            'teacher' => new AdminTeacherResource($teacher),
            'documents' => VerificationDocumentResource::collection($teacher->verificationDocuments),
            'badgeAwards' => BadgeAwardResource::collection($teacher->badgeAwards->whereNull('revoked_at')),
            'badgeCatalog' => BadgeResource::collection(Badge::query()->orderBy('sort_order')->get()),
        ]);
    }

    public function update(UpdateTeacherProfileRequest $request, Teacher $teacher)
    {
        $teacher = $this->teacherService->updateProfile($teacher, $request->validated(), $request->user());

        return $this->success($teacher, 'تم تحديث الملف الشخصي بنجاح');
    }

    /**
     * يسمح للأدمن برفع/حذف صورة معلم نيابة عنه — نفس AuthService المستخدَم
     * في ProfileController::uploadAvatar لكن على مستخدم مستهدَف صراحة بدل
     * المستخدم الحالي (updateAvatar()/deleteAvatar() يقبلان $user منذ البداية).
     */
    public function uploadAvatar(UploadTeacherAvatarRequest $request, Teacher $teacher)
    {
        $teacher->loadMissing('user');
        $this->authService->updateAvatar($teacher->user, $request->file('avatar'));

        return $this->success($teacher->fresh('user'), 'تم تحديث صورة المعلم بنجاح');
    }

    public function deleteAvatar(Teacher $teacher)
    {
        $this->authorize('update', $teacher);

        $teacher->loadMissing('user');
        $this->authService->deleteAvatar($teacher->user);

        return $this->success($teacher->fresh('user'), 'تم حذف صورة المعلم بنجاح');
    }

    /** الأدمن يعيد تعيين كلمة مرور معلم مباشرة — بلا حاجة لمعرفة القديمة، ترسَل الجديدة بالبريد (يوازي StudentController::resetPassword) */
    public function resetPassword(AdminResetTeacherPasswordRequest $request, Teacher $teacher)
    {
        $this->teacherService->resetPasswordByAdmin($teacher, $request->validated('password'), $request->user());

        return $this->success(null, 'تم تغيير كلمة مرور المعلم بنجاح، وأُرسلت له عبر البريد الإلكتروني');
    }

    public function submitForVerification(Teacher $teacher)
    {
        $this->authorize('submitForVerification', $teacher);

        $teacher = $this->teacherService->submitForVerification($teacher);

        return $this->success($teacher, 'تم إرسال طلب التوثيق للمراجعة');
    }

    public function approve(Request $request, Teacher $teacher)
    {
        $this->authorize('approve', $teacher);

        $teacher = $this->teacherService->approve($teacher, $request->user());

        return $this->success($teacher, 'تم توثيق حساب المعلم بنجاح');
    }

    public function reject(RejectTeacherRequest $request, Teacher $teacher)
    {
        $teacher = $this->teacherService->reject($teacher, $request->user(), $request->validated('reason'));

        return $this->success($teacher, 'تم رفض طلب التوثيق');
    }

    public function suspend(SuspendTeacherRequest $request, Teacher $teacher)
    {
        $teacher = $this->teacherService->suspend($teacher, $request->user(), $request->validated('reason'));

        return $this->success($teacher, 'تم تعليق حساب المعلم');
    }

    public function reactivate(Request $request, Teacher $teacher)
    {
        $this->authorize('reactivate', $teacher);

        $teacher = $this->teacherService->reactivate($teacher, $request->user());

        return $this->success($teacher, 'تمت إعادة تفعيل حساب المعلم بنجاح');
    }

    public function destroy(Request $request, Teacher $teacher)
    {
        $this->authorize('delete', $teacher);

        $this->teacherService->deleteTeacher($teacher, $request->user());

        return $this->success(null, 'تم حذف حساب المعلم بنجاح');
    }
}
