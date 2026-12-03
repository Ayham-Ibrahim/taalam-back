<?php

namespace App\Http\Controllers;

use App\Http\Requests\Admin\ImportSeoKeywordsRequest;
use App\Http\Requests\Admin\UpdateSeoSettingRequest;
use App\Models\SeoSetting;
use App\Services\SeoKeywordImportService;

/**
 * نص السيو لكل صفحة ثابتة — قراءة عامة لكل الصفحات دفعة واحدة (الفرونت يطلبها
 * مرة ويخزّنها، فلا حاجة لطلب منفصل لكل صفحة)، وتعديل الأدمن فقط لكل صفحة على حدة.
 * الصفحة التي لم تُعدَّل بعد لا صف لها أصلاً — الفرونت يعتمد عندها على نصّه الافتراضي.
 */
class SeoSettingController extends Controller
{
    public function __construct(
        private readonly SeoKeywordImportService $keywordImportService,
    ) {}

    public function index()
    {
        return $this->success(
            SeoSetting::all()->keyBy('page_key')->map(fn (SeoSetting $s) => [
                'title' => $s->title,
                'description' => $s->description,
                'keywords' => $s->keywords,
                'ogImage' => $s->og_image,
                'noindex' => $s->noindex,
            ])
        );
    }

    public function update(UpdateSeoSettingRequest $request, string $pageKey)
    {
        $setting = SeoSetting::updateOrCreate(['page_key' => $pageKey], $request->validated());

        return $this->success([
            'pageKey' => $setting->page_key,
            'title' => $setting->title,
            'description' => $setting->description,
            'keywords' => $setting->keywords,
            'ogImage' => $setting->og_image,
            'noindex' => $setting->noindex,
        ], 'تم حفظ إعدادات السيو بنجاح');
    }

    /** الأدمن يرفع ملف Excel/CSV بعمود "keyword" — تُدمَج مع كلمات الصفحة الحالية بلا تكرار */
    public function importKeywords(ImportSeoKeywordsRequest $request, string $pageKey)
    {
        $result = $this->keywordImportService->importForPage($pageKey, $request->file('file'));

        return $this->success($result, 'اكتمل استيراد الكلمات المفتاحية');
    }
}
