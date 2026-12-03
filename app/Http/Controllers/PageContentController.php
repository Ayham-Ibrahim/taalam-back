<?php

namespace App\Http\Controllers;

use App\Http\Requests\Admin\UpdatePageContentRequest;
use App\Models\PageContent;

/**
 * نصوص صفحات ثابتة مُخصَّصة من الأدمن — قراءة عامة لكل الصفحات دفعة واحدة
 * (نفس نمط SeoSettingController)، وتعديل الأدمن فقط لكل صفحة على حدة.
 */
class PageContentController extends Controller
{
    public function index()
    {
        return $this->success(
            PageContent::all()->keyBy('page_key')->map(fn (PageContent $p) => $p->content)
        );
    }

    public function update(UpdatePageContentRequest $request, string $pageKey)
    {
        $page = PageContent::updateOrCreate(['page_key' => $pageKey], ['content' => $request->validated('content')]);

        return $this->success($page->content, 'تم حفظ محتوى الصفحة بنجاح');
    }
}
