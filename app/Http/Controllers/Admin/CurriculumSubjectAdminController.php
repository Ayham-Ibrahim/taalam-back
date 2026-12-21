<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\MetaController;
use App\Http\Requests\Admin\CreateCurriculumGradeSubjectRequest;
use App\Http\Requests\Admin\ImportCurriculumGradeSubjectsRequest;
use App\Http\Requests\Admin\UpdateCurriculumSlotRequest;
use App\Models\CurriculumGradeSubject;
use App\Services\CurriculumGradeSubjectImportService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CurriculumSubjectAdminController extends Controller
{
    public function __construct(private readonly CurriculumGradeSubjectImportService $importService) {}

    public function index(Request $request)
    {
        $this->authorize('viewAny', CurriculumGradeSubject::class);

        $validated = $request->validate([
            'curriculum_id' => ['nullable', 'integer', 'exists:curricula,id'],
            'grade' => ['nullable', 'integer', 'min:1', 'max:12'],
        ]);

        $rows = CurriculumGradeSubject::query()
            ->when($validated['curriculum_id'] ?? null, fn ($q, $id) => $q->where('curriculum_id', $id))
            ->when($validated['grade'] ?? null, fn ($q, $grade) => $q->where('grade', $grade))
            ->with(['subject:id,name_ar', 'curriculum:id,name_ar'])
            ->orderBy('curriculum_id')
            ->orderBy('grade')
            ->orderBy('sort_order')
            ->get();

        return $this->success($rows);
    }

    public function store(CreateCurriculumGradeSubjectRequest $request)
    {
        $this->authorize('create', CurriculumGradeSubject::class);

        $data = $request->validated();

        $this->assertNotClassifiedYet($data);

        // نفس الخانة ممكن تنطبق على كذا صف سوا بضغطة حفظ وحدة — كلها أو لا شيء
        try {
            $rows = DB::transaction(fn () => collect($data['grades'])->flatMap(
                fn ($grade) => collect($data['subject_ids'])->map(fn ($subjectId) => CurriculumGradeSubject::create([
                    'curriculum_id' => $data['curriculum_id'],
                    'grade' => $grade,
                    'subject_id' => $subjectId,
                    'role' => $data['role'],
                    'slot_key' => $data['slot_key'] ?? null,
                    'slot_label_ar' => $data['slot_label_ar'] ?? null,
                ]))
            ));
        } catch (UniqueConstraintViolationException $e) {
            // حفظ متزامن (ضغطتان معاً) سبق الفحص أعلاه — نفس الرسالة بدل 500
            $this->assertNotClassifiedYet($data);

            throw $e;
        }

        CurriculumGradeSubject::forgetSlots((int) $data['curriculum_id']);

        return $this->success($rows->values(), 'تمت إضافة الخانة بنجاح', 201);
    }

    /**
     * تعديل خانة كاملة (موادها ونوعها واسمها) بعملية واحدة: إما تُحفظ كلها أو
     * تبقى القديمة كما هي.
     */
    public function updateSlot(UpdateCurriculumSlotRequest $request)
    {
        $this->authorize('update', CurriculumGradeSubject::class);

        $data = $request->validated();

        $rows = DB::transaction(function () use ($data) {
            $current = CurriculumGradeSubject::whereIn('id', $data['row_ids'])->lockForUpdate()->get();
            $first = $current->first();

            $slot = $first === null ? collect() : CurriculumGradeSubject::query()
                ->where('curriculum_id', $first->curriculum_id)
                ->where('grade', $first->grade)
                ->when(
                    $first->slot_key !== null,
                    fn ($q) => $q->where('slot_key', $first->slot_key),
                    fn ($q) => $q->whereKey($first->id),
                )
                ->lockForUpdate()
                ->get();

            // تغيّرت الخانة منذ فتح النموذج (أدمن آخر، أو صفوف من خانات مختلفة)
            if ($slot->isEmpty() || $slot->pluck('id')->sort()->values()->all() !== collect($data['row_ids'])->map(fn ($id) => (int) $id)->sort()->values()->all()) {
                throw ValidationException::withMessages([
                    'row_ids' => ['تغيّرت هذه الخانة منذ فتحها — حدّث الصفحة وأعد المحاولة'],
                ]);
            }

            $taken = CurriculumGradeSubject::query()
                ->where('curriculum_id', $first->curriculum_id)
                ->where('grade', $first->grade)
                ->whereIn('subject_id', $data['subject_ids'])
                ->whereNotIn('id', $slot->pluck('id'))
                ->with('subject:id,name_ar')
                ->get();

            if ($taken->isNotEmpty()) {
                throw ValidationException::withMessages([
                    'subject_ids' => ['مواد مصنَّفة أصلاً بخانة أخرى في هذا الصف: '.$taken->pluck('subject.name_ar')->implode('، ')],
                ]);
            }

            $isGroup = count($data['subject_ids']) > 1;
            $attributes = [
                'role' => $data['role'],
                'slot_key' => $isGroup ? ($first->slot_key ?? 'slot_'.Str::uuid()) : null,
                'slot_label_ar' => $isGroup ? $data['slot_label_ar'] : null,
            ];

            $slot->reject(fn ($row) => in_array($row->subject_id, array_map('intval', $data['subject_ids']), true))->each->delete();

            return collect($data['subject_ids'])->map(fn ($subjectId) => CurriculumGradeSubject::updateOrCreate(
                ['curriculum_id' => $first->curriculum_id, 'grade' => $first->grade, 'subject_id' => $subjectId],
                $attributes + ['sort_order' => $first->sort_order, 'is_active' => $first->is_active],
            ));
        });

        CurriculumGradeSubject::forgetSlots($rows->first()->curriculum_id);

        return $this->success($rows->values(), 'تم تعديل الخانة بنجاح');
    }

    public function import(ImportCurriculumGradeSubjectsRequest $request)
    {
        $this->authorize('create', CurriculumGradeSubject::class);

        $result = $this->importService->import($request->file('file'));

        // أسماء مواد غير موجودة أصلاً بالملف تُنشأ تلقائياً (راجع
        // CurriculumGradeSubjectImportService) — لازم نفضّي كاش قائمة المواد
        // العامة فوراً، وإلا تضل غايبة عن تاب "المواد" وفلاتر البحث لحد
        // انتهاء مدة كاش الساعة
        if ($result['subjects_created'] > 0) {
            Cache::forget('taxonomy:subjects');
            foreach (MetaController::FILTER_CACHE_SCOPES as $scope) {
                Cache::forget(MetaController::filtersCacheKey($scope));
            }
        }

        return $this->success($result, 'تم الاستيراد');
    }

    public function destroy(int $id)
    {
        $this->authorize('delete', CurriculumGradeSubject::class);

        $row = CurriculumGradeSubject::findOrFail($id);
        $row->delete();
        CurriculumGradeSubject::forgetSlots($row->curriculum_id);

        return $this->success(null, 'تم الحذف بنجاح');
    }

    /**
     * المادة تُصنَّف مرة واحدة لكل منهج+صف. المكررة تُرفض بذكر مكانها بدل تجاهلها
     * مع رسالة نجاح — ولا يُحفظ الباقي كي لا تنشأ مجموعة بدائل ناقصة.
     */
    private function assertNotClassifiedYet(array $data): void
    {
        $taken = CurriculumGradeSubject::query()
            ->where('curriculum_id', $data['curriculum_id'])
            ->whereIn('grade', $data['grades'])
            ->whereIn('subject_id', $data['subject_ids'])
            ->with('subject:id,name_ar')
            ->orderBy('grade')
            ->get();

        if ($taken->isEmpty()) {
            return;
        }

        $details = $taken->groupBy('subject_id')
            ->map(fn ($rows) => $rows->first()->subject->name_ar.' (الصف '.$rows->pluck('grade')->implode('، ').')')
            ->implode(' — ');

        throw ValidationException::withMessages([
            'subject_ids' => ["لم يُحفظ شيء، مواد مصنَّفة أصلاً: {$details}. عدّل الخانة الموجودة أو أزل هذه الصفوف."],
        ]);
    }
}
