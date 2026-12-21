<?php

namespace App\Providers;

use App\Channels\WhatsAppChannel;
use App\Listeners\UpdateNotificationLogStatus;
use App\Models\Country;
use App\Models\Course;
use App\Models\CourseField;
use App\Models\Curriculum;
use App\Models\CurriculumGradeSubject;
use App\Models\Language;
use App\Models\Major;
use App\Models\Package;
use App\Models\Region;
use App\Models\Review;
use App\Models\Stage;
use App\Models\Subject;
use App\Models\University;
use App\Models\User;
use App\Observers\CourseObserver;
use App\Observers\PackageObserver;
use App\Observers\ReviewObserver;
use App\Policies\TaxonomyPolicy;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $apiRateLimitingEnabled = $this->apiRateLimitingEnabled();

        Model::preventLazyLoading(! $this->app->environment('production'));
        Model::preventSilentlyDiscardingAttributes(! $this->app->environment('production'));

        foreach ([Curriculum::class, Stage::class, Subject::class, CurriculumGradeSubject::class, University::class, Major::class, CourseField::class, Language::class, Country::class, Region::class] as $model) {
            Gate::policy($model, TaxonomyPolicy::class);
        }

        // تقرير "كل مدرس: عدد الحصص والعائد" — لا نموذج Eloquent مخصّص له كي يستحق Policy كاملة
        Gate::define('view-finance-reports', fn (User $user) => $user->isFinance());

        Event::listen(NotificationSent::class, UpdateNotificationLogStatus::class);

        // قناة 'whatsapp' بالاسم القصير — راجع WhatsAppChannel وSendsWhatsApp
        Notification::extend('whatsapp', fn ($app) => $app->make(WhatsAppChannel::class));

        Package::observe(PackageObserver::class);
        Course::observe(CourseObserver::class);
        Review::observe(ReviewObserver::class);

        // موثّق أعلى حداً من زائر مجهول (يُميَّز بـ IP) — يحمي نقاط الدخول العامة
        // (تسجيل الدخول، بحث السوق) من إساءة الاستخدام دون تقييد المستخدمين الفعليين.
        RateLimiter::for('api', function (Request $request) use ($apiRateLimitingEnabled) {
            if (! $apiRateLimitingEnabled) {
                return Limit::none();
            }

            return $request->user()
                ? Limit::perMinute(120)->by('user:'.$request->user()->id)
                : Limit::perMinute(30)->by('guest:'.$request->ip());
        });

        // 5 محاولات/دقيقة لكل (إيميل + IP) معاً — يمنع التخمين المتكرر بلا التأثير
        // على مستخدم شرعي ينسى كلمة المرور مرة أو اثنتين. راجع routes/api.php (login).
        RateLimiter::for('login', function (Request $request) use ($apiRateLimitingEnabled) {
            if (! $apiRateLimitingEnabled) {
                return Limit::none();
            }

            $key = Str::transliterate(Str::lower((string) $request->input('email'))).'|'.$request->ip();

            return Limit::perMinute(5)->by($key);
        });

        // تسجيل ذاتي — أندر من محاولات الدخول لكن هدفه مختلف: منع إنشاء حسابات
        // وهمية بالجملة (سبام) بدل التخمين. 10/ساعة لكل IP كافية لمستخدم حقيقي.
        RateLimiter::for('register', function (Request $request) use ($apiRateLimitingEnabled) {
            if (! $apiRateLimitingEnabled) {
                return Limit::none();
            }

            return Limit::perHour(10)->by('register:'.$request->ip());
        });

        // رمز تحقق بريد الزائر (الجلسة المجانية بلا حساب) — كل طلب يرسل بريداً: حد لكل بريد
        // يمنع إغراق صندوق شخص بعينه، وحد لكل IP يمنع الإرسال لعناوين كثيرة من مصدر واحد.
        RateLimiter::for('guest-otp', function (Request $request) use ($apiRateLimitingEnabled) {
            if (! $apiRateLimitingEnabled) {
                return Limit::none();
            }

            $email = Str::transliterate(Str::lower((string) $request->input('email')));

            return [
                Limit::perHour(5)->by('guest-otp-email:'.$email),
                Limit::perHour(20)->by('guest-otp-ip:'.$request->ip()),
            ];
        });

        // رمز الدخول برقم الهاتف — حدود الإرسال الفعلية (مهلة إعادة الطلب، عدد الرموز لكل رقم وIP)
        // في PhoneOtpService داخل قاعدة البيانات كي تبقى ولو عُطّل هذا؛ هنا حد سريع إضافي لكل IP
        RateLimiter::for('phone-otp', function (Request $request) use ($apiRateLimitingEnabled) {
            if (! $apiRateLimitingEnabled) {
                return Limit::none();
            }

            return Limit::perMinute(5)->by('phone-otp:'.$request->ip());
        });

        // إدخال الرمز — التخمين محدود أصلاً بعدد المحاولات على كل رمز، وهذا حد إضافي لكل IP
        RateLimiter::for('phone-login', function (Request $request) use ($apiRateLimitingEnabled) {
            if (! $apiRateLimitingEnabled) {
                return Limit::none();
            }

            return Limit::perMinute(10)->by('phone-login:'.$request->ip());
        });

        // الحجز بالرمز — تخمين الرمز محدود أصلاً بعدد المحاولات على كل رمز، وهذا حد إضافي لكل IP
        RateLimiter::for('guest-trial', function (Request $request) use ($apiRateLimitingEnabled) {
            if (! $apiRateLimitingEnabled) {
                return Limit::none();
            }

            return Limit::perHour(20)->by('guest-trial:'.$request->ip());
        });

        // رسالة زائر غير مسجَّل من "تواصل معنا" — ترسل بريداً لكل الأدمن، فحد لكل رقم
        // هاتف يمنع إغراقهم من نفس الزائر، وحد لكل IP يمنع الإرسال بأرقام كثيرة من مصدر واحد
        RateLimiter::for('guest-complaint', function (Request $request) use ($apiRateLimitingEnabled) {
            if (! $apiRateLimitingEnabled) {
                return Limit::none();
            }

            $phone = (string) $request->input('phone');

            return [
                Limit::perDay(3)->by('guest-complaint-phone:'.$phone),
                Limit::perHour(10)->by('guest-complaint-ip:'.$request->ip()),
            ];
        });

        // إرسال رسائل المحادثة — 30/دقيقة لكل مستخدم: أسرع من أي كتابة بشرية، ويوقف سكربت
        // يغرق الطرف الآخر. يشمل الإرسال والتعديل.
        RateLimiter::for('chat-send', function (Request $request) use ($apiRateLimitingEnabled) {
            if (! $apiRateLimitingEnabled) {
                return Limit::none();
            }

            return Limit::perMinute(30)->by('chat-send:'.$request->user()?->id);
        });

        // الإبلاغ من المحادثة يرسل بريداً لكل الأدمن — 10/ساعة لكل مستخدم تكفي أي استخدام
        // شرعي، والتكرار لنفس الرسالة لا يُنشئ شكوى جديدة أصلاً (ComplaintService::fileChatReport)
        RateLimiter::for('chat-report', function (Request $request) use ($apiRateLimitingEnabled) {
            if (! $apiRateLimitingEnabled) {
                return Limit::none();
            }

            return Limit::perHour(10)->by('chat-report:'.$request->user()?->id);
        });

        // رفع ملفات (صورة شخصية، وثيقة توثيق) — عملية مكلفة (تخزين + تحقق أبعاد/نوع)
        // لكل مستخدم موثّق فقط (المسارات كلها خلف auth:sanctum أصلاً)؛ 15/دقيقة يكفي
        // أي استخدام شرعي (إعادة محاولة رفع بعد خطأ) ويمنع استنزاف مساحة التخزين.
        RateLimiter::for('uploads', function (Request $request) use ($apiRateLimitingEnabled) {
            if (! $apiRateLimitingEnabled) {
                return Limit::none();
            }

            return Limit::perMinute(15)->by('uploads:'.$request->user()?->id);
        });

        // تغيير كلمة المرور يتطلب كلمة المرور الحالية أصلاً، لكن هذا سطر دفاع إضافي
        // ضد تخمينها بالقوة الغاشمة عبر نداءات متكررة لنفس الحساب الموثّق.
        RateLimiter::for('password-change', function (Request $request) use ($apiRateLimitingEnabled) {
            if (! $apiRateLimitingEnabled) {
                return Limit::none();
            }

            return Limit::perHour(5)->by('password-change:'.$request->user()?->id);
        });

        // نسيان/إعادة تعيين كلمة المرور — بلا مصادقة، عرضة لنفس مخاطر إغراق
        // البريد بمحاولات متكررة مثل login تماماً؛ نفس النمط (5/دقيقة لكل إيميل+IP).
        RateLimiter::for('password-reset', function (Request $request) use ($apiRateLimitingEnabled) {
            if (! $apiRateLimitingEnabled) {
                return Limit::none();
            }

            $key = Str::transliterate(Str::lower((string) $request->input('email'))).'|'.$request->ip();

            return Limit::perMinute(5)->by($key);
        });

        // حد أدنى موحّد لكل كلمات المرور في التطبيق (تسجيل ذاتي، حساب ينشئه الأدمن...):
        // 8 أحرف + حرف كبير وصغير + رقم دائماً، وفحص كلمات مرور مسرَّبة (uncompromised)
        // في الإنتاج فقط — يستدعي Have I Been Pwned عبر الشبكة، لا داعي له محلياً/بالاختبارات.
        Password::defaults(function () {
            $rule = Password::min(8)->mixedCase()->numbers();

            return $this->app->environment('production') ? $rule->uncompromised() : $rule;
        });
    }

    private function apiRateLimitingEnabled(): bool
    {
        return (bool) config('app.api_rate_limiting_enabled', $this->app->environment('production'));
    }
}
