<?php

namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Thin client for the BigBlueButton API (create + signed join URLs).
 * Every call degrades gracefully to `false`/a best-effort URL instead of
 * throwing — a BBB outage or missing credentials must never break the
 * booking/session lifecycle (queued jobs would otherwise fail-and-retry
 * forever against a server that simply isn't configured yet).
 */
class BigBlueButtonService
{
    /**
     * دخول الأدمن: مشرف كالمعلم، فيُميَّز بـ userID ثابت يظهر في تقرير BBB (ext_user_id) ويُستبعد
     * من مراقبة الحضور (SessionAttendanceReportService). روابط المعلم والطالب نفسها بلا userID.
     */
    public const ADMIN_USER_ID = 'admin';

    /**
     * مهلة حذف الغرفة بعد خروج آخر مشارك — افتراضي BBB دقيقة واحدة فقط، فكان انقطاع
     * إنترنت قصير للطرفين معاً يُنهي الغرفة ويُظهر "الاجتماع انتهى" عند العودة.
     */
    private const EXPIRE_WHEN_LAST_USER_LEFT_MINUTES = 10;

    /** محاولات التأكد من جاهزية الغرفة بعد create قبل إرجاع النجاح (انظر waitUntilReady). */
    private const READY_CHECK_ATTEMPTS = 3;

    private const READY_CHECK_DELAY_MS = 700;

    /**
     * $durationMinutes: يُنهي BBB الاجتماع تلقائياً بعد هذه المدة من لحظة create
     * (0 = بلا حد).
     * $expireIfNoUserJoinedMinutes: يحذف BBB أي غرفة لم يدخلها أحد خلال 5 دقائق من
     * create افتراضياً — فغرفة مُجهَّزة قبل الموعد كانت تُحذف قبل أن يصل أحد، فتُنشأ
     * من جديد لحظة أول ضغطة "انضمام" ويُحوَّل صاحبها قبل جاهزيتها. 0 = افتراضي BBB.
     */
    public function createMeeting(string $meetingId, string $meetingName, string $attendeePw, string $moderatorPw, int $durationMinutes = 0, int $expireIfNoUserJoinedMinutes = 0): bool
    {
        if ($this->fakeRooms()) {
            return true;
        }

        if (! $this->isConfigured()) {
            return false;
        }

        try {
            $params = [
                'name' => $meetingName,
                'meetingID' => $meetingId,
                'attendeePW' => $attendeePw,
                'moderatorPW' => $moderatorPw,
                'record' => 'true',
                'duration' => (string) max(0, $durationMinutes),
                'meetingExpireWhenLastUserLeftInMinutes' => (string) self::EXPIRE_WHEN_LAST_USER_LEFT_MINUTES,
                // BBB يرسل تقرير الحضور هنا عند انتهاء الاجتماع (BbbAnalyticsCallbackController)
                'meta_analytics-callback-url' => route('bbb.analytics-callback', ['token' => $this->callbackToken($meetingId)]),
            ];

            if ($expireIfNoUserJoinedMinutes > 0) {
                $params['meetingExpireIfNoUserJoinedInMinutes'] = (string) $expireIfNoUserJoinedMinutes;
            }

            $response = Http::timeout(10)->get($this->signedUrl('create', $params));

            $xml = $response->ok() ? @simplexml_load_string($response->body()) : null;
            $success = $xml !== false && $xml !== null && (string) $xml->returncode === 'SUCCESS';

            if (! $success) {
                Log::warning('bbb.create_meeting_failed', [
                    'meetingId' => $meetingId,
                    'status' => $response->status(),
                    'body' => $response->body(),
                ]);

                return false;
            }

            return $this->waitUntilReady($meetingId);
        } catch (Throwable $e) {
            Log::warning('bbb.create_meeting_exception', ['meetingId' => $meetingId, 'message' => $e->getMessage()]);

            return false;
        }
    }

    public function buildJoinUrl(string $meetingId, string $password, string $fullName = 'Guest', ?string $userId = null): string
    {
        return $this->signedUrl('join', array_filter([
            'meetingID' => $meetingId,
            'fullName' => $fullName,
            'password' => $password,
            'userID' => $userId,
        ], fn ($value) => $value !== null));
    }

    /** رابط دخول الأدمن مشرفاً — لا يُحسب معلماً في تقرير BBB (ADMIN_USER_ID) */
    public function buildAdminJoinUrl(string $meetingId, string $moderatorPassword): string
    {
        return $this->buildJoinUrl($meetingId, $moderatorPassword, 'Admin', self::ADMIN_USER_ID);
    }

    /**
     * رمز رابط تقرير BBB لكل اجتماع (HMAC لـ meetingID بسرّنا) — يُضاف للرابط في create ويعود معه
     * التقرير. لا يُعتمد على JWT الذي يوقّعه BBB لأن سيرفر الاجتماع الفعلي يوقّعه بسرّ غير سرّنا.
     */
    public function callbackToken(string $meetingId): string
    {
        return hash_hmac('sha256', "analytics-callback|{$meetingId}", (string) config('services.bbb.secret'));
    }

    /** الرمز يخص هذا الاجتماع بعينه — رمز اجتماع لا يصلح لتقرير اجتماع آخر */
    public function verifyCallbackToken(?string $meetingId, ?string $token): bool
    {
        return filled(config('services.bbb.secret')) && filled($meetingId) && filled($token)
            && hash_equals($this->callbackToken($meetingId), $token);
    }

    /**
     * وقت إنشاء الاجتماع الحالي على BBB (createTime) — null إن لم يكن موجوداً أو تعذّر السؤال.
     * يميّز اجتماعاً قديماً من آخر أُعيد إنشاؤه بنفس meetingID.
     */
    public function meetingCreatedAt(string $meetingId): ?Carbon
    {
        if ($this->fakeRooms() || ! $this->isConfigured()) {
            return null;
        }

        try {
            $response = Http::timeout(10)->get($this->signedUrl('getMeetingInfo', [
                'meetingID' => $meetingId,
            ]));

            $xml = $response->ok() ? @simplexml_load_string($response->body()) : null;

            if ($xml === false || $xml === null || (string) $xml->returncode !== 'SUCCESS' || ! (int) $xml->createTime) {
                return null;
            }

            return Carbon::createFromTimestampMs((int) $xml->createTime, config('app.timezone'));
        } catch (Throwable $e) {
            Log::warning('bbb.get_meeting_info_exception', ['meetingId' => $meetingId, 'message' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * يُنهي الاجتماع ويُخرج كل من فيه. اجتماع غير موجود (لم يُنشأ أو انتهى مسبقاً) = نجاح — المطلوب
     * ألا يبقى مفتوحاً. الانضمام التالي يعيد إنشاءه بنفس meetingID (SessionService::resolveJoinUrl).
     */
    public function endMeeting(string $meetingId, string $moderatorPw): bool
    {
        if ($this->fakeRooms()) {
            return true;
        }

        if (! $this->isConfigured()) {
            return false;
        }

        try {
            $response = Http::timeout(10)->get($this->signedUrl('end', [
                'meetingID' => $meetingId,
                'password' => $moderatorPw,
            ]));

            $xml = $response->ok() ? @simplexml_load_string($response->body()) : null;
            $success = $xml !== false && $xml !== null
                && ((string) $xml->returncode === 'SUCCESS' || (string) $xml->messageKey === 'notFound');

            if (! $success) {
                Log::warning('bbb.end_meeting_failed', [
                    'meetingId' => $meetingId,
                    'status' => $response->status(),
                    'body' => $response->body(),
                ]);
            }

            return $success;
        } catch (Throwable $e) {
            Log::warning('bbb.end_meeting_exception', ['meetingId' => $meetingId, 'message' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * "يعمل" بمعنى BBB الحرفي: انضم إليه أحد فعلاً على الأقل. لا تصلح كبوّابة
     * سماح بالانضمام — أول شخص يحاول الدخول (طالب أو معلم) يجدها دوماً false
     * لأن لا أحد انضمّ بعد، فتُحظَر أول محاولة انضمام إلى الأبد. استُخدمت هكذا
     * خطأً سابقاً في resolveJoinUrl، انظر meetingExists() للبديل الصحيح.
     */
    public function isMeetingRunning(string $meetingId): bool
    {
        if (! $this->isConfigured()) {
            return false;
        }

        try {
            $response = Http::timeout(10)->get($this->signedUrl('isMeetingRunning', [
                'meetingID' => $meetingId,
            ]));

            $xml = $response->ok() ? @simplexml_load_string($response->body()) : null;

            return $xml !== false && $xml !== null
                && (string) $xml->returncode === 'SUCCESS'
                && (string) $xml->running === 'true';
        } catch (Throwable $e) {
            Log::warning('bbb.is_meeting_running_exception', ['meetingId' => $meetingId, 'message' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * قبل فتح رابط الانضمام الخام (الذي يُرجع XML غير منسّق مباشرةً في
     * المتصفح عند الفشل — اجتماع لم يُنشأ بعد على BBB، أو انتهى)، يجب
     * التحقق أن الغرفة مُنشأة فعلاً على خادم BBB. لا نستطيع "التقاط" فشل
     * التنقّل المباشر لرابط join بعد فتحه — لذا التحقق يجب أن يحدث هنا أولاً.
     *
     * عمداً getMeetingInfo لا isMeetingRunning: الأخيرة تُرجع "running=false"
     * لأي اجتماع لم ينضم إليه أحد بعد حتى لو أُنشئ بنجاح تام — فتمنع أول
     * انضمام إلى الأبد (لا أحد يستطيع أن يكون "الأول" إن كان الانضمام نفسه
     * مشروطاً بوجود شخص منضمّ مسبقاً). getMeetingInfo تُرجع returncode=FAILED
     * فقط حين يكون الاجتماع غير موجود فعلياً على الخادم (SUCCESS بصرف النظر
     * عن عدد المشاركين الحاليين، صفراً أو أكثر).
     *
     * اجتماع انتهى (خرج الجميع، أو انتهت مدته، أو أُنهي) يبقى في ذاكرة BBB قليلاً
     * فيُرجع getMeetingInfo نجاحاً له، لكن join يرفضه بـ XML خام (meetingForciblyEnded)
     * — فيُعامَل هنا كغير موجود كي يُعاد إنشاؤه بدل إعطاء رابط ميت.
     */
    public function meetingExists(string $meetingId): bool
    {
        if ($this->fakeRooms()) {
            return true;
        }

        if (! $this->isConfigured()) {
            return false;
        }

        try {
            $response = Http::timeout(5)->get($this->signedUrl('getMeetingInfo', [
                'meetingID' => $meetingId,
            ]));

            $xml = $response->ok() ? @simplexml_load_string($response->body()) : null;

            if ($xml === false || $xml === null || (string) $xml->returncode !== 'SUCCESS') {
                return false;
            }

            $ended = (string) $xml->hasBeenForciblyEnded === 'true'
                || ((string) $xml->endTime !== '' && (string) $xml->endTime !== '0');

            return ! $ended;
        } catch (Throwable $e) {
            Log::warning('bbb.get_meeting_info_exception', ['meetingId' => $meetingId, 'message' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * create يُرجع SUCCESS قبل أن تصبح الغرفة قابلة للانضمام فعلاً أحياناً (خصوصاً
     * تحت الضغط)، فكان من يُحوَّل فوراً بعد إنشائها يرى XML خام (notFound). نتأكد
     * من ظهورها في getMeetingInfo قبل اعتبار الإنشاء ناجحاً.
     */
    private function waitUntilReady(string $meetingId): bool
    {
        for ($attempt = 1; $attempt <= self::READY_CHECK_ATTEMPTS; $attempt++) {
            if ($this->meetingExists($meetingId)) {
                return true;
            }

            if ($attempt < self::READY_CHECK_ATTEMPTS) {
                usleep(self::READY_CHECK_DELAY_MS * 1000);
            }
        }

        Log::warning('bbb.meeting_not_ready_after_create', ['meetingId' => $meetingId]);

        return false;
    }

    /**
     * تُرجع رابط تشغيل التسجيل (playback) لكل meetingID تسجيله منشور فعلاً —
     * مفتاح المصفوفة meetingID، والقيمة رابط التشغيل. أي meetingID لا يظهر في
     * النتيجة يعني فقط أن تسجيله ليس جاهزاً بعد (لا يزال قيد المعالجة على BBB)
     * أو لم يُسجَّل أصلاً — لا خطأ يستحق استثناءً لأجله. استعلام واحد لعدة
     * اجتماعات معاً (BBB يدعم meetingID مفصولة بفواصل) بدل استعلام لكل جلسة.
     */
    public function getRecordingUrls(array $meetingIds): array
    {
        if (! $this->isConfigured() || empty($meetingIds)) {
            return [];
        }

        try {
            $response = Http::timeout(15)->get($this->signedUrl('getRecordings', [
                'meetingID' => implode(',', $meetingIds),
            ]));

            $xml = $response->ok() ? @simplexml_load_string($response->body()) : null;

            if ($xml === false || $xml === null || (string) $xml->returncode !== 'SUCCESS') {
                return [];
            }

            $urls = [];

            foreach ($xml->recordings->recording as $recording) {
                if ((string) $recording->published !== 'true') {
                    continue;
                }

                $meetingId = (string) $recording->meetingID;
                $format = null;

                // presentation هو التنسيق القياسي الوحيد المقبول للعرض في المتصفح.
                // لا نتراجع لأي تنسيق آخر (video خام، notes...) إن لم يتوفر — بعضها
                // (notes تحديداً) كثيراً ما يُخدَّم كملف PDF ثابت لا فيديو، فكان
                // $format يبقى قائمة SimpleXML الخام لكل التنسيقات حين لا يوجد
                // presentation، و(string) $format->url عليها يُرجع صامتاً رابط أول
                // عنصر فيها بدل تجاهل التسجيل — يفتح المستخدم PDF ظانّاً أنه الفيديو.
                foreach ($recording->playback->format as $candidate) {
                    if ((string) $candidate->type === 'presentation') {
                        $format = $candidate;
                        break;
                    }
                }

                if ($format !== null && $meetingId !== '' && (string) $format->url !== '') {
                    $urls[$meetingId] = (string) $format->url;
                }
            }

            return $urls;
        } catch (Throwable $e) {
            Log::warning('bbb.get_recordings_exception', ['meetingIds' => $meetingIds, 'message' => $e->getMessage()]);

            return [];
        }
    }

    /**
     * تقارير الجلسة PDF (Learning Analytics) لكل meetingID — تنسيق report_pdf يضيفه
     * مشغّل خادم BBB (riadvice) لكل تسجيل منشور. للجلسة الواحدة أكثر من تسجيل إن أُعيد
     * إنشاء غرفتها (لكل مرة internal meeting مستقل وتقرير مستقل)، فالقيمة قائمة مرتّبة
     * زمنياً مع وقت بداية ونهاية كل اجتماع (Unix ثوانٍ) ليُستبعد ما كان خارج موعد الجلسة.
     * meetingID غائب = لا تقرير جاهز بعد. الملف عام برابطه (لا يحتاج توقيعاً).
     *
     * @return array<string, list<array{url: string, start: int, end: int}>>
     */
    public function getMeetingReports(array $meetingIds): array
    {
        if (! $this->isConfigured() || empty($meetingIds)) {
            return [];
        }

        try {
            $response = Http::timeout(15)->get($this->signedUrl('getRecordings', [
                'meetingID' => implode(',', $meetingIds),
            ]));

            $xml = $response->ok() ? @simplexml_load_string($response->body()) : null;

            if ($xml === false || $xml === null || (string) $xml->returncode !== 'SUCCESS') {
                return [];
            }

            $reports = [];

            foreach ($xml->recordings->recording as $recording) {
                $meetingId = (string) $recording->meetingID;

                if ((string) $recording->published !== 'true' || $meetingId === '') {
                    continue;
                }

                foreach ($recording->playback->format as $format) {
                    if ((string) $format->type === 'report_pdf' && (string) $format->url !== '') {
                        $reports[$meetingId][(int) $recording->startTime] = [
                            'url' => (string) $format->url,
                            'start' => intdiv((int) $recording->startTime, 1000),
                            'end' => intdiv((int) $recording->endTime, 1000),
                        ];
                    }
                }
            }

            return array_map(function (array $meetings) {
                ksort($meetings);

                return array_values($meetings);
            }, $reports);
        } catch (Throwable $e) {
            Log::warning('bbb.get_report_pdfs_exception', ['meetingIds' => $meetingIds, 'message' => $e->getMessage()]);

            return [];
        }
    }

    /**
     * هل خادم BBB يستجيب أصلاً؟ جذر الـ API يُرجع returncode=SUCCESS ورقم الإصدار بلا
     * checksum — فيفرّق بين BBB معطّل/معلّق وبين فشل create لجلسة بعينها.
     */
    public function isReachable(): bool
    {
        if ($this->fakeRooms()) {
            return true;
        }

        if (! $this->isConfigured()) {
            return false;
        }

        try {
            $response = Http::timeout(5)->get(rtrim((string) config('services.bbb.url'), '/'));
            $xml = $response->ok() ? @simplexml_load_string($response->body()) : null;

            return $xml !== false && $xml !== null && (string) $xml->returncode === 'SUCCESS';
        } catch (Throwable $e) {
            Log::warning('bbb.reachability_check_exception', ['message' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * وضع الغرف الوهمية (BBB_FAKE_ROOMS) — للتطوير المحلي فقط: يُعتبر كل اجتماع
     * مُنشأً وموجوداً بلا أي اتصال بخادم BBB، فينجح الانضمام ويُسجَّل الحضور.
     * محصور بـ APP_ENV=local حتى لا يُفعَّل خطأً على الإنتاج.
     */
    private function fakeRooms(): bool
    {
        return app()->isLocal() && (bool) config('services.bbb.fake_rooms');
    }

    private function isConfigured(): bool
    {
        return filled(config('services.bbb.url')) && filled(config('services.bbb.secret'));
    }

    private function signedUrl(string $callName, array $params): string
    {
        $baseUrl = rtrim((string) (config('services.bbb.url') ?: 'https://bbb.example.com'), '/');
        $secret = (string) config('services.bbb.secret');
        $queryString = http_build_query($params);
        $checksum = hash($this->algorithm(), $callName.$queryString.$secret);

        return "{$baseUrl}/{$callName}?{$queryString}&checksum={$checksum}";
    }

    private function algorithm(): string
    {
        return config('services.bbb.checksum_algorithm', 'sha1');
    }
}
