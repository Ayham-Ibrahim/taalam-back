<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Services\GoogleAnalyticsService;
use Illuminate\Http\Request;

/** إحصائيات الزوار (GA4) بلوحة تحكم الأدمن — نفس بوابة تفويض صفحات المراقبة (Setting::viewAny). */
class VisitorAnalyticsController extends Controller
{
    public function __construct(private readonly GoogleAnalyticsService $analytics) {}

    public function overview(Request $request)
    {
        $this->authorize('viewAny', Setting::class);

        $request->validate([
            'days' => ['nullable', 'integer', 'in:7,30,90'],
        ]);

        return $this->success($this->analytics->overview($request->integer('days', 30)));
    }
}
