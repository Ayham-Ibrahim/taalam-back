<?php

namespace App\Http\Controllers\Session;

use App\Http\Controllers\Controller;
use App\Services\BigBlueButtonService;
use App\Services\SessionAttendanceReportService;
use Illuminate\Http\Request;

/**
 * BBB يستدعي هذا المسار مباشرة عند انتهاء كل اجتماع (meta_analytics-callback-url في create) — التحقق
 * برمز الاجتماع في الرابط (callbackToken) لا Sanctum. التقرير يُحفظ فقط بلا أثر على الحضور أو المستحقات.
 */
class BbbAnalyticsCallbackController extends Controller
{
    public function __construct(
        private readonly BigBlueButtonService $bbb,
        private readonly SessionAttendanceReportService $reports,
    ) {}

    public function __invoke(Request $request)
    {
        $payload = $request->json()->all();

        if (! $this->bbb->verifyCallbackToken($payload['meeting_id'] ?? null, $request->query('token'))) {
            return $this->error('توقيع غير صالح', 401);
        }

        $this->reports->store($payload);

        return $this->success(null, 'تم استلام التقرير');
    }
}
