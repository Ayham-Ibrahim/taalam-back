<?php

namespace App\Http\Controllers;

use App\Http\Requests\Admin\ImportSubjectsRequest;
use App\Http\Requests\Taxonomy\TaxonomyItemRequest;
use App\Models\Country;
use App\Models\CourseField;
use App\Models\Curriculum;
use App\Models\CurriculumGradeSubject;
use App\Models\Language;
use App\Models\Major;
use App\Models\Region;
use App\Models\Stage;
use App\Models\Subject;
use App\Models\University;
use App\Services\SubjectImportService;
use App\Support\CurriculumStageGrades;
use Illuminate\Support\Facades\Cache;

class TaxonomyController extends Controller
{
    private const MODELS = [
        'curricula' => Curriculum::class,
        'stages' => Stage::class,
        'subjects' => Subject::class,
        'universities' => University::class,
        'majors' => Major::class,
        'course_fields' => CourseField::class,
        'languages' => Language::class,
        'countries' => Country::class,
        'regions' => Region::class,
    ];

    // الجداول التي لا تملك عمود sort_order (universities/majors/languages)
    private const HAS_SORT_ORDER = [
        'curricula' => true,
        'stages' => true,
        'subjects' => true,
        'universities' => false,
        'majors' => false,
        'course_fields' => true,
        'languages' => false,
        'countries' => true,
        'regions' => true,
    ];

    private const CACHE_TTL = 3600;

    public function index(string $type)
    {
        $modelClass = $this->resolveModel($type);
        $this->authorize('viewAny', $modelClass);

        $items = Cache::remember($this->cacheKey($type), self::CACHE_TTL, function () use ($modelClass, $type) {
            $query = $modelClass::query();

            if (self::HAS_SORT_ORDER[$type]) {
                $query->orderBy('sort_order');
            }

            return $query->orderBy('id')->get();
        });

        return $this->success($items);
    }

    public function store(TaxonomyItemRequest $request, string $type)
    {
        $modelClass = $this->resolveModel($type);
        $this->authorize('create', $modelClass);

        $item = $modelClass::create($request->validated());

        $this->forgetCaches($type);

        return $this->success($item, 'تم الإنشاء بنجاح', 201);
    }

    /** استيراد دفعي من إكسل — راجع SubjectImportService. حالياً لمواد subjects فقط. */
    public function importSubjects(ImportSubjectsRequest $request, SubjectImportService $service)
    {
        $this->authorize('create', Subject::class);

        $result = $service->import($request->file('file'));

        $this->forgetCaches('subjects');

        return $this->success($result, 'تم الاستيراد');
    }

    public function update(TaxonomyItemRequest $request, string $type, int $id)
    {
        $modelClass = $this->resolveModel($type);
        $this->authorize('update', $modelClass);

        $item = $modelClass::findOrFail($id);
        $item->update($request->validated());

        $this->forgetCaches($type);

        return $this->success($item, 'تم التحديث بنجاح');
    }

    public function destroy(string $type, int $id)
    {
        $modelClass = $this->resolveModel($type);
        $this->authorize('delete', $modelClass);

        $modelClass::findOrFail($id)->delete();

        $this->forgetCaches($type);

        return $this->success(null, 'تم الحذف بنجاح');
    }

    private function resolveModel(string $type): string
    {
        abort_unless(isset(self::MODELS[$type]), 404, 'نوع التصنيف غير معروف');

        return self::MODELS[$type];
    }

    /**
     * يمسح كذلك خيارات فلاتر البحث المخبَّأة (MetaController::filters) — وإلا
     * يبقى مثلاً نطاق صفوف مرحلة عُدِّل للتو أو مادة جديدة غائبين عن صفحة البحث
     * حتى انتهاء مدة الكاش (ساعة).
     */
    private function forgetCaches(string $type): void
    {
        Cache::forget($this->cacheKey($type));
        Cache::memo()->forget(CurriculumStageGrades::STAGES_CACHE_KEY);
        // خانات المناهج تحمل أسماء المواد ضمنها
        if ($type === 'subjects') {
            CurriculumGradeSubject::forgetSlots(...Curriculum::pluck('id'));
        }
        foreach (MetaController::FILTER_CACHE_SCOPES as $scope) {
            Cache::forget(MetaController::filtersCacheKey($scope));
        }
    }

    private function cacheKey(string $type): string
    {
        return "taxonomy:{$type}";
    }
}
