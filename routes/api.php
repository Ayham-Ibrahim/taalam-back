<?php

use App\Http\Controllers\AcademicSupporter\AcademicSupporterController;
use App\Http\Controllers\AcademicSupporter\AcademicSupporterGalleryItemController;
use App\Http\Controllers\AcademicSupporter\AcademicSupporterSearchController;
use App\Http\Controllers\Accountant\AccountantController;
use App\Http\Controllers\Admin\AdminConversationController;
use App\Http\Controllers\Admin\AdminDashboardController;
use App\Http\Controllers\Admin\AuditLogController;
use App\Http\Controllers\Admin\ChatUnreadAlertController;
use App\Http\Controllers\Admin\ImportBatchController;
use App\Http\Controllers\Admin\NotificationLogController;
use App\Http\Controllers\Admin\SubscriptionRenewalController;
use App\Http\Controllers\Admin\VisitorAnalyticsController;
use App\Http\Controllers\Admin\WhatsAppBroadcastController;
use App\Http\Controllers\Admin\SettingsController;
use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\Auth\PhoneAuthController;
use App\Http\Controllers\Booking\BookingController;
use App\Http\Controllers\Booking\EnrollmentController;
use App\Http\Controllers\Booking\FinanceBookingController;
use App\Http\Controllers\Booking\GuestTrialBookingController;
use App\Http\Controllers\Campaign\CampaignController;
use App\Http\Controllers\Chat\ConversationController;
use App\Http\Controllers\Chat\MessageController;
use App\Http\Controllers\Complaint\ComplaintController;
use App\Http\Controllers\Coupon\CouponController;
use App\Http\Controllers\Coupon\MultiPackageCouponController;
use App\Http\Controllers\Coupon\SupportPackageCouponController;
use App\Http\Controllers\Course\CourseController;
use App\Http\Controllers\Employee\EmployeeController;
use App\Http\Controllers\Employee\EmployeePayrollController;
use App\Http\Controllers\Expense\ExpenseController;
use App\Http\Controllers\FavoriteController;
use App\Http\Controllers\FeaturedReviewController;
use App\Http\Controllers\LegalPageController;
use App\Http\Controllers\HeroImageController;
use App\Http\Controllers\MetaController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\Package\AvailabilityController;
use App\Http\Controllers\Package\CampaignPackageController;
use App\Http\Controllers\Package\PackageController;
use App\Http\Controllers\PageContentController;
use App\Http\Controllers\Payment\PaymentWebhookController;
use App\Http\Controllers\Payout\FinancePayoutController;
use App\Http\Controllers\Payout\PayoutController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\Report\AcademicSupportFinanceReportController;
use App\Http\Controllers\Report\GrowthReportController;
use App\Http\Controllers\Report\PlatformNetProfitReportController;
use App\Http\Controllers\Report\StudentsLocationReportController;
use App\Http\Controllers\Report\TeachersLocationReportController;
use App\Http\Controllers\Report\StudentsReportController;
use App\Http\Controllers\Report\TeacherSessionsReportController;
use App\Http\Controllers\Report\TeacherStudentsReportController;
use App\Http\Controllers\Reschedule\RescheduleRequestController;
use App\Http\Controllers\Review\ReviewController;
use App\Http\Controllers\SeoSettingController;
use App\Http\Controllers\Session\BbbAnalyticsCallbackController;
use App\Http\Controllers\Session\ClassSessionController;
use App\Http\Controllers\Session\PendingActionsController;
use App\Http\Controllers\Session\SessionAttachmentController;
use App\Http\Controllers\Session\SessionAttendanceController;
use App\Http\Controllers\Session\SessionQualityRatingController;
use App\Http\Controllers\Student\SiblingController;
use App\Http\Controllers\Student\StudentController;
use App\Http\Controllers\Student\StudentImportController;
use App\Http\Controllers\SupporterPayout\SupporterPayoutController;
use App\Http\Controllers\SupportPackage\SupportPackageController;
use App\Http\Controllers\AcademicSupporter\PublicSupportPackageController;
use App\Http\Controllers\SupportPackagePurchase\GuestSupportPackagePurchaseController;
use App\Http\Controllers\SupportPackagePurchase\SupportPackagePurchaseController;
use App\Http\Controllers\Admin\CurriculumSubjectAdminController;
use App\Http\Controllers\CurriculumStageGradeController;
use App\Http\Controllers\CurriculumSubjectController;
use App\Http\Controllers\TaxonomyController;
use App\Http\Controllers\Teacher\BadgeController;
use App\Http\Controllers\Teacher\TeacherAcademicSupportController;
use App\Http\Controllers\Teacher\TeacherAvailabilityTimeController;
use App\Http\Controllers\Teacher\TeacherController;
use App\Http\Controllers\Teacher\TeacherExperienceController;
use App\Http\Controllers\Teacher\TeacherFaqController;
use App\Http\Controllers\Teacher\TeacherImportController;
use App\Http\Controllers\Teacher\TeacherVideoController;
use App\Http\Controllers\Teacher\VerificationDocumentController;
use App\Http\Controllers\TeacherSearchController;
use Illuminate\Support\Facades\Route;

Route::prefix('auth')->group(function () {
    Route::middleware('throttle:register')->post('register/student', [AuthController::class, 'registerStudent']);
    Route::middleware('throttle:register')->post('register/teacher', [AuthController::class, 'registerTeacher']);
    Route::middleware('throttle:login')->post('login', [AuthController::class, 'login']);
    Route::middleware('throttle:password-reset')->post('forgot-password', [AuthController::class, 'forgotPassword']);
    Route::middleware('throttle:password-reset')->post('reset-password', [AuthController::class, 'resetPassword']);

    // دخول الطالب والمعلم برقم هاتفه ورمز واتساب (PhoneOtpService) — الإدارة بالبريد (auth/login)
    Route::get('login-options', [PhoneAuthController::class, 'options']);
    Route::middleware('throttle:phone-otp')->post('phone/code', [PhoneAuthController::class, 'sendLoginCode']);
    Route::middleware('throttle:phone-login')->post('phone/login', [PhoneAuthController::class, 'login']);
    // رقم مكرر بين حسابات مستقلة: login يعيد الحسابات وتذكرة، ثم يُختار الحساب هنا
    Route::middleware('throttle:phone-login')->post('phone/login/choose', [PhoneAuthController::class, 'chooseLoginAccount']);
    // تسجيل الطالب برقمه (والحملة): رمز على الرقم أولاً، ثم يُرسل مع بيانات التسجيل
    Route::middleware('throttle:phone-otp')->post('register/phone/code', [PhoneAuthController::class, 'sendRegisterCode']);
    // حساب قديم مسجّل بالبريد بلا رقم يربط رقمه (يثبت كلمة مروره ثم الرقم برمز) — كي لا ينشئ حساباً مكرراً
    Route::middleware(['throttle:login', 'throttle:phone-otp'])->post('phone/link/code', [PhoneAuthController::class, 'sendLinkCode']);
    Route::middleware(['throttle:login', 'throttle:phone-login'])->post('phone/link', [PhoneAuthController::class, 'linkPhone']);

    Route::middleware('auth:sanctum')->group(function () {
        Route::post('logout', [AuthController::class, 'logout']);
        Route::get('me', [AuthController::class, 'me']);
    });
});

Route::middleware(['auth:sanctum', 'throttle:uploads'])->post('me/avatar', [ProfileController::class, 'uploadAvatar']);
Route::middleware('auth:sanctum')->delete('me/avatar', [ProfileController::class, 'deleteAvatar']);
Route::middleware('auth:sanctum')->put('me/profile', [ProfileController::class, 'updateProfile']);
// الطالب يحدد دولته وولايته وحدهما (نافذة تطلبهما ممن سجّل قبل إضافتهما) — بلا بقية الحقول الأكاديمية
Route::middleware('auth:sanctum')->put('me/location', [StudentController::class, 'updateMyLocation']);
Route::middleware(['auth:sanctum', 'throttle:password-change'])->put('me/password', [ProfileController::class, 'updatePassword']);
// تغيير رقم الهاتف بإثبات ملكية الرقم الجديد برمز واتساب — الرقم وسيلة دخول الطالب
Route::middleware(['auth:sanctum', 'throttle:phone-otp'])->post('me/phone/code', [PhoneAuthController::class, 'sendPhoneChangeCode']);
Route::middleware(['auth:sanctum', 'throttle:phone-login'])->put('me/phone', [PhoneAuthController::class, 'confirmPhoneChange']);

// حسابات الإخوة — الطالب الأساسي يضيف إخوته ويبدّل بين حسابات العائلة (SiblingAccountService)
Route::middleware('auth:sanctum')->group(function () {
    Route::get('me/siblings', [SiblingController::class, 'index']);
    Route::post('me/siblings', [SiblingController::class, 'store']);
    Route::post('me/switch-account/{user}', [SiblingController::class, 'switch']);
    Route::middleware('throttle:password-change')->put('me/siblings/{user}/password', [SiblingController::class, 'updatePassword']);
});

Route::post('teachers/accept-invitation', [TeacherController::class, 'acceptInvitation']);

Route::prefix('taxonomy')->group(function () {
    Route::get('{type}', [TaxonomyController::class, 'index']);

    Route::middleware('auth:sanctum')->group(function () {
        // مسار حرفي "subjects/import" (مقطعين) لا يتطابق مع {type} (مقطع واحد) — ترتيبه هون غير مهم
        Route::post('subjects/import', [TaxonomyController::class, 'importSubjects']);
        Route::post('{type}', [TaxonomyController::class, 'store']);
        Route::put('{type}/{id}', [TaxonomyController::class, 'update']);
        Route::delete('{type}/{id}', [TaxonomyController::class, 'destroy']);
    });
});

// "خانات" منهج+صف → مواد صحيحة (مع دعم مجموعات بدائل OR) — راجع CurriculumSubjectController
Route::get('curriculum-subjects', [CurriculumSubjectController::class, 'index']);
// تجاوزات حدود المرحلة الخاصة بمنهج معيّن (أمريكي/بريطاني) — راجع CurriculumStageGrades
Route::get('curriculum-stage-grades', [CurriculumStageGradeController::class, 'index']);

Route::middleware('auth:sanctum')->group(function () {
    Route::get('admin/curriculum-subjects', [CurriculumSubjectAdminController::class, 'index']);
    Route::post('admin/curriculum-subjects', [CurriculumSubjectAdminController::class, 'store']);
    Route::put('admin/curriculum-subjects/slot', [CurriculumSubjectAdminController::class, 'updateSlot']);
    Route::post('admin/curriculum-subjects/import', [CurriculumSubjectAdminController::class, 'import']);
    Route::delete('admin/curriculum-subjects/{id}', [CurriculumSubjectAdminController::class, 'destroy']);
});

// وصول خاص لملفات التوثيق — محمي بتوقيع مؤقت فقط (RULE-06)، لا auth:sanctum هنا عمداً
Route::get('verification-documents/{document}/download', [VerificationDocumentController::class, 'download'])
    ->middleware('signed')
    ->name('verification-documents.download');

// فتح مرفق جلسة — نفس النمط: توقيع مؤقت فقط، يُولَّد لمن يحق له رؤية الملف
Route::get('session-attachments/{attachment}/download', [SessionAttachmentController::class, 'download'])
    ->middleware('signed')
    ->name('session-attachments.download');

// زر "انضم" في بريد التذكير — موقّع لكل مستلم كي يمرّ الانضمام عبر المنصة فيُسجَّل في
// session_join_logs (بدل رابط BBB الخام). لا auth:sanctum: يُفتح من البريد مباشرة.
Route::get('class-sessions/{session}/join-redirect/{user}', [ClassSessionController::class, 'joinRedirect'])
    ->middleware('signed')
    ->name('class-sessions.join-redirect');

// Stripe يستدعي هذا المسار مباشرة — التحقق يتم عبر توقيع Stripe-Signature وليس Sanctum
Route::post('webhooks/stripe', [PaymentWebhookController::class, 'stripe']);

// تقرير حضور BBB عند انتهاء كل اجتماع — التحقق بتوقيع JWT من سرّ BBB وليس Sanctum
Route::post('webhooks/bbb/analytics', BbbAnalyticsCallbackController::class)->name('bbb.analytics-callback');

// بحث السوق العام، ملف المعلم العام، باقاته النشطة، وتقييماته — بلا مصادقة عمداً.
// الحجز نفسه فقط يتطلب تسجيل الدخول (داخل مجموعة auth:sanctum أدناه).
Route::get('teachers/search', [TeacherSearchController::class, 'index']);
Route::get('teachers/featured', [TeacherSearchController::class, 'featured']);
// قبل teachers/{teacher} العام — وإلا يُلتقط "export" كمعرّف معلم
Route::middleware('auth:sanctum')->get('teachers/export', [TeacherController::class, 'export']);
Route::middleware('auth:sanctum')->get('teachers/export/columns', [TeacherController::class, 'exportColumns']);
Route::get('teachers/{teacher}', [TeacherController::class, 'show']);
Route::get('teachers/{teacher}/packages', [PackageController::class, 'indexForTeacher']);
Route::get('teachers/{teacher}/courses', [CourseController::class, 'indexForTeacher']);
// باقات الدعم الأكاديمي للمدرس الجامعي — عرض عام ببروفايله كبقية باقاته (الشراء للطالب الجامعي فقط)
Route::get('teachers/{teacher}/support-packages', [TeacherAcademicSupportController::class, 'index']);
Route::get('teachers/{teacher}/reviews', [ReviewController::class, 'indexForTeacher']);
Route::get('teachers/{teacher}/rating-summary', [ReviewController::class, 'ratingSummaryForTeacher']);

// إحصائيات الصفحة الرئيسية وخيارات فلاتر البحث — بلا مصادقة عمداً
Route::get('meta/stats', [MetaController::class, 'stats']);
Route::get('meta/filters', [MetaController::class, 'filters']);
Route::get('meta/contact-info', [MetaController::class, 'contactInfo']);
Route::get('meta/hero-settings', [MetaController::class, 'heroSettings']);
Route::get('meta/booking-rules', [MetaController::class, 'bookingRules']);
Route::get('meta/top-subjects', [MetaController::class, 'topSubjects']);
Route::get('meta/search-suggestions', [MetaController::class, 'searchSuggestions']);

// رسالة زائر غير مسجَّل من نموذج "تواصل معنا" — بلا حساب، برقم هاتفه فقط (ComplaintService::fileGuest)
Route::middleware('throttle:guest-complaint')->post('complaints/guest', [ComplaintController::class, 'storeGuest']);

// أوقات معلم الباقة المشغولة — عامة كي يرى الزائر (حجز الجلسة المجانية بلا حساب) الأوقات المتاحة
Route::get('packages/{package}/busy-slots', [PackageController::class, 'busySlots']);
Route::get('packages/{package}/available-slots', [PackageController::class, 'availableSlots']);

// حجز الباقة المجانية بلا حساب — رمز تحقق على البريد ثم الحجز به (GuestTrialBookingService)
Route::middleware('throttle:guest-otp')->post('packages/{package}/guest-trial/code', [GuestTrialBookingController::class, 'sendCode']);
Route::middleware('throttle:guest-trial')->post('packages/{package}/guest-trial/bookings', [GuestTrialBookingController::class, 'store']);

// شراء باقة دعم أكاديمي عبر رابط مشاركة بلا حساب — رمز تحقق على واتساب ثم الشراء به (GuestSupportPackagePurchaseService)
Route::middleware('throttle:phone-otp')->post('support-packages/{supportPackage}/guest-purchase/code', [GuestSupportPackagePurchaseController::class, 'sendCode']);
Route::middleware('throttle:phone-login')->post('support-packages/{supportPackage}/guest-purchase', [GuestSupportPackagePurchaseController::class, 'store']);

// عرض باقة دعم واحدة عبر رابط مشاركة مباشر — بلا تصفّح عام للداعم نفسه (راجع PublicSupportPackageController)
Route::get('support-packages/{supportPackage}/public', [PublicSupportPackageController::class, 'show']);

// صفحة هبوط الحملة الإعلانية والتسجيل من رابطها — بلا مصادقة عمداً
Route::get('campaigns/{slug}', [CampaignController::class, 'show']);
Route::get('campaigns/{slug}/packages', [CampaignPackageController::class, 'forCampaign']);
Route::middleware('throttle:register')->post('campaigns/{slug}/register', [CampaignController::class, 'register']);

// سياسة الخصوصية والشروط والأحكام — قراءة عامة، التعديل محمي ضمن مجموعة auth:sanctum أدناه
Route::get('legal-pages/{legalPage:slug}', [LegalPageController::class, 'show']);

// نص السيو لكل صفحة — قراءة عامة، التعديل محمي ضمن مجموعة auth:sanctum أدناه
Route::get('seo', [SeoSettingController::class, 'index']);

// نصوص محتوى الصفحات الثابتة المُخصَّصة من الأدمن — قراءة عامة، التعديل محمي أدناه
Route::get('content', [PageContentController::class, 'index']);

// صور الهيرو العائمة (تجربة محلية) — قراءة عامة، الرفع/الحذف/الترتيب محمي أدناه
Route::get('hero-images', [HeroImageController::class, 'index']);

// تقييمات مميزة يختارها الأدمن لقسم "ماذا يقول طلابنا" — قراءة عامة، الإدارة محمية أدناه
Route::get('featured-reviews', [FeaturedReviewController::class, 'index']);

Route::middleware('auth:sanctum')->group(function () {
    Route::get('dashboard/admin', [AdminDashboardController::class, 'overview']);

    Route::get('teachers', [TeacherController::class, 'index']);
    Route::post('teachers', [TeacherController::class, 'store']);
    Route::post('teachers/create-account', [TeacherController::class, 'createAccount']);
    Route::post('teachers/import', [TeacherImportController::class, 'store']);
    Route::get('teachers/{teacher}/admin-detail', [TeacherController::class, 'adminDetail']);
    Route::post('teachers/{teacher}/academic-supporter', [TeacherAcademicSupportController::class, 'store']);
    Route::put('teachers/{teacher}', [TeacherController::class, 'update']);
    Route::post('teachers/{teacher}/submit-for-verification', [TeacherController::class, 'submitForVerification']);
    Route::post('teachers/{teacher}/approve', [TeacherController::class, 'approve']);
    Route::post('teachers/{teacher}/reject', [TeacherController::class, 'reject']);
    Route::post('teachers/{teacher}/suspend', [TeacherController::class, 'suspend']);
    Route::post('teachers/{teacher}/reactivate', [TeacherController::class, 'reactivate']);
    Route::put('teachers/{teacher}/password', [TeacherController::class, 'resetPassword']);
    Route::delete('teachers/{teacher}', [TeacherController::class, 'destroy']);

    Route::middleware('throttle:uploads')->post('teachers/{teacher}/verification-documents', [VerificationDocumentController::class, 'store']);
    Route::get('verification-documents', [VerificationDocumentController::class, 'index']);
    Route::post('verification-documents/{document}/approve', [VerificationDocumentController::class, 'approve']);
    Route::post('verification-documents/{document}/reject', [VerificationDocumentController::class, 'reject']);
    Route::post('verification-documents/{document}/download-url', [VerificationDocumentController::class, 'downloadUrl']);

    Route::middleware('throttle:uploads')->post('teachers/{teacher}/avatar', [TeacherController::class, 'uploadAvatar']);
    Route::delete('teachers/{teacher}/avatar', [TeacherController::class, 'deleteAvatar']);
    Route::post('teachers/{teacher}/videos', [TeacherVideoController::class, 'store']);
    Route::delete('teacher-videos/{video}', [TeacherVideoController::class, 'destroy']);
    Route::post('teachers/{teacher}/faqs', [TeacherFaqController::class, 'store']);
    Route::put('teacher-faqs/{faq}', [TeacherFaqController::class, 'update']);
    Route::delete('teacher-faqs/{faq}', [TeacherFaqController::class, 'destroy']);
    Route::post('teachers/{teacher}/experiences', [TeacherExperienceController::class, 'store']);
    Route::put('teacher-experiences/{experience}', [TeacherExperienceController::class, 'update']);
    Route::delete('teacher-experiences/{experience}', [TeacherExperienceController::class, 'destroy']);
    Route::get('academic-supporters', [AcademicSupporterController::class, 'index']);
    Route::post('academic-supporters/create-account', [AcademicSupporterController::class, 'createAccount']);
    Route::get('academic-supporters/{academicSupporter}/admin-detail', [AcademicSupporterController::class, 'show']);
    Route::put('academic-supporters/{academicSupporter}', [AcademicSupporterController::class, 'update']);
    Route::put('academic-supporters/{academicSupporter}/password', [AcademicSupporterController::class, 'resetPassword']);
    Route::post('academic-supporters/{academicSupporter}/suspend', [AcademicSupporterController::class, 'suspend']);
    Route::post('academic-supporters/{academicSupporter}/reactivate', [AcademicSupporterController::class, 'reactivate']);
    Route::delete('academic-supporters/{academicSupporter}', [AcademicSupporterController::class, 'destroy']);

    Route::middleware('throttle:uploads')->post('academic-supporters/{academicSupporter}/gallery-items', [AcademicSupporterGalleryItemController::class, 'store']);
    Route::delete('academic-supporter-gallery-items/{item}', [AcademicSupporterGalleryItemController::class, 'destroy']);

    // تصفّح/بروفايل الداعم الأكاديمي — حصراً للطالب الجامعي (تحقق إضافي داخل الكنترولر نفسه)
    Route::get('academic-supporters/search', [AcademicSupporterSearchController::class, 'index']);
    Route::get('academic-supporters/{academicSupporter}', [AcademicSupporterSearchController::class, 'show']);

    Route::get('support-package-purchases', [SupportPackagePurchaseController::class, 'index']);
    Route::get('support-package-purchases/finance', [SupportPackagePurchaseController::class, 'finance']); // قبل support-package-purchases/{id}
    Route::get('support-package-purchases/{supportPackagePurchase}', [SupportPackagePurchaseController::class, 'show']);
    Route::post('support-packages/{supportPackage}/purchases', [SupportPackagePurchaseController::class, 'store']);
    Route::post('support-package-purchases/{supportPackagePurchase}/checkout', [SupportPackagePurchaseController::class, 'checkout']);
    Route::get('support-package-purchases/{supportPackagePurchase}/invoice', [SupportPackagePurchaseController::class, 'downloadInvoice']);

    Route::get('badges', [BadgeController::class, 'index']);
    Route::post('teachers/{teacher}/badges', [BadgeController::class, 'grant']);
    Route::post('badge-awards/{badgeAward}/revoke', [BadgeController::class, 'revoke']);

    Route::get('packages', [PackageController::class, 'index']);
    Route::post('packages', [PackageController::class, 'store']);
    Route::post('packages/apply-availability', [PackageController::class, 'applyAvailabilityToAll']);
    Route::get('packages/flexible-quota', [PackageController::class, 'flexibleQuota']); // قبل packages/{package}
    Route::get('packages/{package}', [PackageController::class, 'show']);
    Route::put('packages/{package}', [PackageController::class, 'update']);
    Route::delete('packages/{package}', [PackageController::class, 'destroy']);
    Route::put('packages/{package}/schedules', [PackageController::class, 'updateSchedules']);
    Route::put('packages/{package}/details', [PackageController::class, 'updateApproved']);
    Route::post('packages/{package}/price-change/approve', [PackageController::class, 'approvePriceChange']);
    Route::post('packages/{package}/price-change/reject', [PackageController::class, 'rejectPriceChange']);
    Route::post('packages/{package}/submit', [PackageController::class, 'submit']);
    Route::post('packages/{package}/disable', [PackageController::class, 'disable']);
    Route::post('packages/{package}/enable', [PackageController::class, 'enable']);
    Route::post('packages/{package}/approve', [PackageController::class, 'approve']);
    Route::post('packages/{package}/reject', [PackageController::class, 'reject']);
    Route::post('packages/{package}/toggle-featured', [PackageController::class, 'toggleFeatured']);

    Route::get('support-packages', [SupportPackageController::class, 'index']);
    Route::post('support-packages', [SupportPackageController::class, 'store']);
    Route::get('support-packages/{supportPackage}', [SupportPackageController::class, 'show']);
    Route::put('support-packages/{supportPackage}', [SupportPackageController::class, 'update']);
    Route::post('support-packages/{supportPackage}/approve', [SupportPackageController::class, 'approve']);
    Route::post('support-packages/{supportPackage}/reject', [SupportPackageController::class, 'reject']);
    Route::post('support-packages/{supportPackage}/disable', [SupportPackageController::class, 'disable']);
    Route::post('support-packages/{supportPackage}/enable', [SupportPackageController::class, 'enable']);

    Route::get('packages/{package}/coupons', [CouponController::class, 'index']);
    Route::post('packages/{package}/coupons', [CouponController::class, 'store']);
    Route::put('coupons/{coupon}', [CouponController::class, 'update']);
    Route::delete('coupons/{coupon}', [CouponController::class, 'destroy']);
    // كوبونات الأدمن متعددة الباقات — الحذف عبر DELETE coupons/{coupon} أعلاه
    Route::get('admin/multi-package-coupons', [MultiPackageCouponController::class, 'index']);
    Route::post('admin/multi-package-coupons', [MultiPackageCouponController::class, 'store']);
    Route::put('admin/multi-package-coupons/{coupon}', [MultiPackageCouponController::class, 'update']);
    Route::get('support-packages/{supportPackage}/coupons', [SupportPackageCouponController::class, 'index']);
    Route::post('support-packages/{supportPackage}/coupons', [SupportPackageCouponController::class, 'store']);

    Route::get('teachers/{teacher}/availability-slots', [AvailabilityController::class, 'indexSlots']);
    Route::post('teachers/{teacher}/availability-slots', [AvailabilityController::class, 'storeSlot']);
    Route::delete('teachers/{teacher}/availability-slots/{slot}', [AvailabilityController::class, 'destroySlot']);
    Route::post('teachers/{teacher}/blackouts', [AvailabilityController::class, 'storeBlackout']);
    Route::delete('teachers/{teacher}/blackouts/{blackout}', [AvailabilityController::class, 'destroyBlackout']);

    Route::get('teachers/{teacher}/availability-times', [TeacherAvailabilityTimeController::class, 'index']);
    Route::post('teachers/{teacher}/availability-times', [TeacherAvailabilityTimeController::class, 'store']);
    Route::delete('teachers/{teacher}/availability-times/{time}', [TeacherAvailabilityTimeController::class, 'destroy']);

    Route::get('courses', [CourseController::class, 'index']);
    Route::post('courses', [CourseController::class, 'store']);
    Route::get('courses/{course}', [CourseController::class, 'show']);
    Route::put('courses/{course}', [CourseController::class, 'update']);
    Route::post('courses/{course}/submit', [CourseController::class, 'submit']);
    Route::post('courses/{course}/disable', [CourseController::class, 'disable']);
    Route::post('courses/{course}/enable', [CourseController::class, 'enable']);
    Route::post('courses/{course}/approve', [CourseController::class, 'approve']);
    Route::post('courses/{course}/reject', [CourseController::class, 'reject']);

    Route::get('bookings', [BookingController::class, 'index']);
    Route::get('bookings/export', [BookingController::class, 'export']); // قبل bookings/{booking}
    Route::get('bookings/{booking}', [BookingController::class, 'show']);
    Route::post('packages/{package}/bookings/individual', [BookingController::class, 'bookIndividual']);
    Route::post('packages/{package}/bookings/group', [BookingController::class, 'joinGroup']);
    Route::post('packages/{package}/bookings/manual', [BookingController::class, 'createManual']);

    // حسابات الحملة: باقاتها المخفضة، والتحويل لحساب طبيعي. الأدمن: الحملات وباقاتها
    Route::get('campaign-packages', [CampaignPackageController::class, 'index']);
    Route::post('me/convert-account', [CampaignController::class, 'convertAccount']);
    Route::get('admin/campaigns', [CampaignController::class, 'index']);
    Route::post('admin/campaigns', [CampaignController::class, 'store']);
    Route::put('admin/campaigns/{campaign}', [CampaignController::class, 'update']);
    Route::post('admin/campaign-packages', [CampaignPackageController::class, 'store']);
    Route::put('admin/campaign-packages/{package}', [CampaignPackageController::class, 'update']);
    Route::put('admin/campaign-packages/{package}/campaign',[CampaignPackageController::class, 'assignCampaign']);
    Route::post('admin/teachers/{teacher}/flexible-packages', [PackageController::class, 'storeFlexibleForTeacher']);
    Route::post('bookings/{booking}/extend', [BookingController::class, 'extend']);
    Route::post('bookings/{booking}/extend-for-student', [BookingController::class, 'extendForStudent'])->name('bookings.extend-for-student');
    Route::post('bookings/{booking}/approve', [BookingController::class, 'approveRequest']);
    Route::post('bookings/{booking}/reject', [BookingController::class, 'rejectRequest']);
    Route::post('bookings/{booking}/checkout', [BookingController::class, 'checkout']);
    Route::post('bookings/{booking}/coupon', [BookingController::class, 'applyCoupon']);
    Route::get('bookings/{booking}/invoice', [BookingController::class, 'downloadInvoice']);
    Route::delete('bookings/{booking}', [BookingController::class, 'destroy']);

    Route::get('enrollments', [EnrollmentController::class, 'index']);
    Route::get('enrollments/{enrollment}', [EnrollmentController::class, 'show']);
    Route::post('courses/{course}/enrollments', [EnrollmentController::class, 'store']);
    Route::post('courses/{course}/enrollments/manual', [EnrollmentController::class, 'createManual']);
    Route::post('enrollments/{enrollment}/checkout', [EnrollmentController::class, 'checkout']);
    Route::post('enrollments/{enrollment}/coupon', [EnrollmentController::class, 'applyCoupon']);
    Route::get('enrollments/{enrollment}/invoice', [EnrollmentController::class, 'downloadInvoice']);

    Route::get('reschedule-policy', [RescheduleRequestController::class, 'policy']);
    Route::get('reschedule-requests', [RescheduleRequestController::class, 'index']);
    Route::get('reschedule-requests/{rescheduleRequest}', [RescheduleRequestController::class, 'show']);
    Route::post('class-sessions/{session}/reschedule-requests', [RescheduleRequestController::class, 'store']);
    // اقتراح موعد جلسة تعويضية (غياب المعلم) — نفس مسار رد الطرف الآخر والتصعيد
    Route::post('class-sessions/{session}/makeup-requests', [RescheduleRequestController::class, 'storeMakeup']);
    Route::post('reschedule-requests/{rescheduleRequest}/approve', [RescheduleRequestController::class, 'approve']);
    Route::post('reschedule-requests/{rescheduleRequest}/reject', [RescheduleRequestController::class, 'reject']);
    // رد الطرف الآخر على الاقتراح (المسار التلقائي) — القبول يطبّق الموعد، والرفض يحيله للأدمن
    Route::post('reschedule-requests/{rescheduleRequest}/accept', [RescheduleRequestController::class, 'accept']);
    Route::post('reschedule-requests/{rescheduleRequest}/decline', [RescheduleRequestController::class, 'decline']);

    // كل ما ينتظر تصرّف الطالب/المعلم (طلبات بانتظار رده + جلسات قابلة للتعويض) — للوحته
    Route::get('my-pending-actions', [PendingActionsController::class, 'index']);
    Route::get('class-sessions', [ClassSessionController::class, 'index']);
    Route::get('class-sessions/export', [ClassSessionController::class, 'export']); // قبل class-sessions/{session}
    Route::get('class-sessions/{session}', [ClassSessionController::class, 'show']);
    Route::get('class-sessions/{session}/join', [ClassSessionController::class, 'join']);
    // مرفقات الجلسة: تبادل الملفات بين المعلم والطالب مباشرة (بلا موظف وسيط)
    Route::get('class-sessions/{session}/attachments', [SessionAttachmentController::class, 'index']);
    Route::middleware('throttle:uploads')->post('class-sessions/{session}/attachments', [SessionAttachmentController::class, 'store']);
    Route::delete('session-attachments/{attachment}', [SessionAttachmentController::class, 'destroy']);
    // تقييم جودة الجلسة: الطالب يقيّم بعد انتهائها، والأدمن وحده يرى التقييمات
    Route::get('session-quality/{token}', [SessionQualityRatingController::class, 'show']);
    Route::post('session-quality/{token}', [SessionQualityRatingController::class, 'store']);
    Route::get('session-quality-ratings', [SessionQualityRatingController::class, 'index']);
    Route::patch('class-sessions/{session}/schedule', [ClassSessionController::class, 'reschedule']);
    Route::post('class-sessions/{session}/makeup', [ClassSessionController::class, 'createMakeup']);
    Route::post('class-sessions/{session}/attendance', [ClassSessionController::class, 'markAttendance']);
    Route::get('class-sessions/{session}/attendance-report', [ClassSessionController::class, 'attendanceReport']);

    Route::post('session-attendees/{attendee}/present', [SessionAttendanceController::class, 'markPresent']);
    Route::post('session-attendees/{attendee}/absent', [SessionAttendanceController::class, 'recordAbsence']);
    // معطَّل: تسجيل غياب المعلم يدوياً (SessionService::recordTeacherNoShow) سابق للحضور التلقائي
    // ويتعارض معه — لا يفحص حالة الجلسة، فيقبل جلسة مكتملة حكم الحضور التلقائي بانعقادها وصُرف
    // مستحقها (يبقى البند المصروف)، ويقبل التكرار على نفس الجلسة: تعويضية جديدة في كل مرة بموعد
    // تلقائي بعد أسبوع بلا فحص تعارض، وزيادة no_show_count حتى الإيقاف التلقائي للمعلم بجلسة واحدة.
    // غياب المعلم يُحسم الآن تلقائياً (teacher_absent بنسبة 0% في completeEndedSessions) والتعويضية
    // عبر class-sessions/{session}/makeup. لا تستدعيه الواجهة. ملاحظة: كان المسار الوحيد الذي يزيد
    // no_show_count ويطبّق teacher_no_show_warning_threshold/suspend_threshold — لا يُعاد تفعيله قبل
    // إضافة هذه الحمايات أو نقل الاحتساب إلى الحضور التلقائي.
    // Route::post('class-sessions/{session}/no-show-teacher', [SessionAttendanceController::class, 'teacherNoShow']);

    Route::get('complaints', [ComplaintController::class, 'index']);
    Route::get('complaints/{complaint}', [ComplaintController::class, 'show']);
    Route::post('complaints', [ComplaintController::class, 'store']);
    Route::post('complaints/{complaint}/resolve', [ComplaintController::class, 'resolve']);
    Route::post('complaints/{complaint}/escalate', [ComplaintController::class, 'escalate']);

    // المحادثة بين الطالب والمعلم/الداعم — تُفتح تلقائياً عند التأكيد، أو يبدؤها الطالب مع معلم (teacher_id)
    Route::get('conversations', [ConversationController::class, 'index']);
    Route::post('conversations', [ConversationController::class, 'store']);
    Route::get('conversations/{conversation}', [ConversationController::class, 'show']);
    Route::post('conversations/{conversation}/read', [ConversationController::class, 'markRead']);
    Route::get('conversations/{conversation}/presence', [ConversationController::class, 'presence']);
    Route::get('conversations/{conversation}/messages', [MessageController::class, 'index']);
    Route::middleware('throttle:chat-send')->post('conversations/{conversation}/messages', [MessageController::class, 'store']);
    Route::middleware('throttle:chat-send')->patch('messages/{message}', [MessageController::class, 'update']);
    Route::delete('messages/{message}', [MessageController::class, 'destroy']);
    // withTrashed: الإبلاغ عن رسالة حذفها مرسلها بعد أن رآها الطرف الآخر
    Route::middleware('throttle:chat-report')->post('messages/{message}/report', [MessageController::class, 'report'])->withTrashed();
    Route::get('chat/unread-count', [ConversationController::class, 'unreadCount']);
    // الأدمن: الاطلاع من الشكوى المرتبطة فقط، والحظر ورفعه
    Route::get('admin/complaints/{complaint}/conversation', [AdminConversationController::class, 'showFromComplaint']);
    Route::post('admin/conversations/{conversation}/block', [AdminConversationController::class, 'block']);
    Route::post('admin/conversations/{conversation}/unblock', [AdminConversationController::class, 'unblock']);

    // ترتيب مقصود: export مسار حرفي ثابت — يجب تسجيله قبل payouts/{payout} كي
    // لا يحاول Route Model Binding مطابقة "export" كأنه معرّف مستحقات رقمي.
    Route::post('accountants', [AccountantController::class, 'store']);
    Route::get('payouts/export', [PayoutController::class, 'export']);
    Route::get('payouts', [PayoutController::class, 'index']);
    Route::get('payouts/{payout}', [PayoutController::class, 'show']);
    Route::get('payouts/{payout}/invoice', [PayoutController::class, 'downloadInvoice']);
    // زر الأدمن والمحاسب: كشف لكل معلم بكل مستحقاته غير المصروفة حتى لحظة الضغط — مسار حرفي ثابت، لا يتعارض
    // مع payouts/{payout}. التوليد لمعلم واحد بفترة حرة (teachers/{teacher}/payouts/generate) أُزيل:
    // كان يُنتج كشوفاً متداخلة ومتكررة لنفس المعلم بفترات مختلفة.
    Route::post('payouts/generate', [PayoutController::class, 'generate']);
    Route::post('payouts/{payout}/mark-paid', [PayoutController::class, 'markPaid']);

    // صفحة الحجوزات والمدفوعات: حجوزات الحصص + اشتراكات الدعم الأكاديمي بترقيم صفحات موحّد من السيرفر
    Route::get('finance/bookings', [FinanceBookingController::class, 'index']);

    // زر التوليد الموحّد في صفحة المستحقات المالية: المعلمون + الداعمون + رواتب شهر — FinancePayoutService
    Route::post('finance/payouts/generate', [FinancePayoutController::class, 'generate']);
    // تحديد كل الكشوف غير المدفوعة كمدفوعة بفلتر الشهر — تبويب واحد أو الثلاثة (scope)
    Route::post('finance/payouts/mark-paid', [FinancePayoutController::class, 'markAllPaid']);
    // التصدير الشامل: ملف بثلاث أوراق (المعلمون، الداعمون، الرواتب) بفلاتر الصفحة المشتركة
    Route::get('finance/payouts/export', [FinancePayoutController::class, 'export']);

    // كشوف مستحقات الداعمين الأكاديميين (الأدمن والمحاسب) — export قبل {supporterPayout} لنفس السبب أعلاه
    Route::get('supporter-payouts/export', [SupporterPayoutController::class, 'export']);
    Route::get('supporter-payouts', [SupporterPayoutController::class, 'index']);
    Route::get('supporter-payouts/{supporterPayout}', [SupporterPayoutController::class, 'show']);
    Route::get('supporter-payouts/{supporterPayout}/invoice', [SupporterPayoutController::class, 'downloadInvoice']);
    Route::post('supporter-payouts/{supporterPayout}/mark-paid', [SupporterPayoutController::class, 'markPaid']);

    // الموظفون الإداريون ورواتبهم الشهرية (الأدمن والمحاسب — EmployeePolicy). المسارات الحرفية
    // (report/export/generate) قبل payroll/{salary} لنفس سبب payouts/export أعلاه.
    Route::get('employees', [EmployeeController::class, 'index']);
    Route::post('employees', [EmployeeController::class, 'store']);
    Route::get('employees/{employee}', [EmployeeController::class, 'show']);
    Route::put('employees/{employee}', [EmployeeController::class, 'update']);
    Route::delete('employees/{employee}', [EmployeeController::class, 'destroy']);
    Route::post('employees/{employee}/adjustments', [EmployeeController::class, 'storeAdjustment']);
    Route::delete('employee-adjustments/{adjustment}', [EmployeeController::class, 'destroyAdjustment']);
    Route::get('payroll/report/export', [EmployeePayrollController::class, 'exportReport']);
    Route::get('payroll/report', [EmployeePayrollController::class, 'report']);
    Route::get('payroll/export', [EmployeePayrollController::class, 'export']);
    Route::post('payroll/generate', [EmployeePayrollController::class, 'generate']);
    Route::get('payroll/rates', [EmployeePayrollController::class, 'rates']);
    Route::put('payroll/rates', [EmployeePayrollController::class, 'updateRates']);
    Route::get('payroll', [EmployeePayrollController::class, 'index']);
    Route::post('payroll/{salary}/mark-paid', [EmployeePayrollController::class, 'markPaid']);

    // ترتيب مقصود: export قبل أي مسار بمعرّف لاحقاً لنفس السابقة أعلاه (export/{id})
    Route::get('reports/teacher-sessions/export', [TeacherSessionsReportController::class, 'export']);
    Route::get('reports/teacher-sessions', [TeacherSessionsReportController::class, 'index']);
    Route::get('reports/academic-support/export', [AcademicSupportFinanceReportController::class, 'export']);
    Route::get('reports/academic-support', [AcademicSupportFinanceReportController::class, 'index']);
    // صافي أرباح المنصة: أرباح الحصص + أرباح الدعم الأكاديمي − رواتب الموظفين − مصاريف المنصة
    Route::get('expenses', [ExpenseController::class, 'index']);
    Route::post('expenses', [ExpenseController::class, 'store']);
    Route::put('expenses/{expense}', [ExpenseController::class, 'update']);
    Route::delete('expenses/{expense}', [ExpenseController::class, 'destroy']);
    Route::get('reports/platform-profit/export', [PlatformNetProfitReportController::class, 'export']);
    Route::get('reports/platform-profit', [PlatformNetProfitReportController::class, 'index']);
    // نمو المنصة: مؤشرات الفترة مقابل السابقة المماثلة + اتجاه 12 شهراً
    Route::get('reports/growth/months/export', [GrowthReportController::class, 'exportMonths']);
    Route::get('reports/growth/months', [GrowthReportController::class, 'compareMonths']);
    Route::get('reports/growth/export', [GrowthReportController::class, 'export']);
    Route::get('reports/growth/students', [GrowthReportController::class, 'students']);
    Route::get('reports/growth', [GrowthReportController::class, 'index']);
    // تقرير التسويق: الطلاب حسب الموقع (دولة ← ولاية) × المنهج
    Route::get('reports/students-location/export', [StudentsLocationReportController::class, 'export']);
    Route::get('reports/students-location/students', [StudentsLocationReportController::class, 'students']);
    Route::get('reports/students-location', [StudentsLocationReportController::class, 'index']);
    // تقرير التسويق للمعلمين: الدولة × المنهج/المادة
    Route::get('reports/teachers-location/export', [TeachersLocationReportController::class, 'export']);
    Route::get('reports/teachers-location/teachers', [TeachersLocationReportController::class, 'teachers']);
    Route::get('reports/teachers-location', [TeachersLocationReportController::class, 'index']);
    Route::get('reports/students/export', [StudentsReportController::class, 'export']);
    Route::get('reports/students', [StudentsReportController::class, 'index']);
    // طلاب كل معلم: من دفع اشتراكاً عنده خلال فترة بالأشهر — صف لكل (معلم، طالب)
    Route::get('reports/teacher-students/export', [TeacherStudentsReportController::class, 'export']);
    Route::get('reports/teacher-students', [TeacherStudentsReportController::class, 'index']);

    Route::get('me/reviews', [ReviewController::class, 'myReviews']);
    Route::get('reviews', [ReviewController::class, 'index']);
    Route::post('class-sessions/{session}/reviews', [ReviewController::class, 'store']);
    Route::post('teachers/{teacher}/reviews', [ReviewController::class, 'storeForTeacher']);
    Route::put('reviews/{review}', [ReviewController::class, 'update']);
    Route::post('reviews/{review}/respond', [ReviewController::class, 'respond']);
    Route::post('reviews/{review}/hide', [ReviewController::class, 'hide']);
    Route::post('reviews/{review}/unhide', [ReviewController::class, 'unhide']);
    Route::post('reviews/{review}/report', [ReviewController::class, 'report']);
    Route::post('teachers/{teacher}/reviews/import', [ReviewController::class, 'importForTeacher']);
    Route::get('teachers/{teacher}/reviews/seeded', [ReviewController::class, 'seededForTeacher']);
    Route::delete('reviews/{review}', [ReviewController::class, 'destroy']);

    Route::get('favorites', [FavoriteController::class, 'index']);
    Route::post('favorites/teachers/{teacher}', [FavoriteController::class, 'toggleTeacher']);
    Route::post('favorites/courses/{course}', [FavoriteController::class, 'toggleCourse']);

    Route::get('notifications', [NotificationController::class, 'index']);
    Route::get('notifications/unread-count', [NotificationController::class, 'unreadCount']);
    Route::post('notifications/mark-all-read', [NotificationController::class, 'markAllRead']);
    Route::post('notifications/{notification}/read', [NotificationController::class, 'markRead']);

    Route::post('students/import', [StudentImportController::class, 'store']);
    Route::post('students/create-account', [StudentController::class, 'store']);
    Route::get('students', [StudentController::class, 'index']);
    // قبل students/{student} — وإلا يُلتقط "export" كمعرّف طالب
    Route::get('students/export', [StudentController::class, 'export']);
    Route::get('students/export/columns', [StudentController::class, 'exportColumns']);
    Route::get('students/{student}', [StudentController::class, 'show']);
    Route::put('students/{student}', [StudentController::class, 'update']);
    Route::put('students/{student}/account', [StudentController::class, 'updateAccount']);
    Route::put('students/{student}/password', [StudentController::class, 'resetPassword']);
    Route::get('students/{student}/siblings', [StudentController::class, 'siblings']);
    Route::post('students/{student}/siblings', [StudentController::class, 'addSibling']);
    Route::middleware('throttle:uploads')->post('students/{student}/avatar', [StudentController::class, 'uploadAvatar']);
    Route::delete('students/{student}/avatar', [StudentController::class, 'deleteAvatar']);

    Route::get('admin/settings', [SettingsController::class, 'index']);
    Route::put('admin/settings/{key}', [SettingsController::class, 'update']);
    Route::put('admin/legal-pages/{legalPage:slug}', [LegalPageController::class, 'update']);
    Route::put('admin/seo/{pageKey}', [SeoSettingController::class, 'update']);
    Route::post('admin/seo/{pageKey}/keywords/import', [SeoSettingController::class, 'importKeywords']);
    Route::put('admin/content/{pageKey}', [PageContentController::class, 'update']);
    Route::middleware('throttle:uploads')->post('admin/hero-images', [HeroImageController::class, 'store']);
    // POST لا PUT عمداً — يستقبل أحياناً ملف صورة جديد (multipart/form-data)
    Route::middleware('throttle:uploads')->post('admin/hero-images/{heroImage}/update', [HeroImageController::class, 'update']);
    Route::delete('admin/hero-images/{heroImage}', [HeroImageController::class, 'destroy']);
    Route::post('admin/hero-images/{heroImage}/reorder', [HeroImageController::class, 'reorder']);
    Route::post('admin/featured-reviews', [FeaturedReviewController::class, 'store']);
    Route::delete('admin/featured-reviews/{featuredReview}', [FeaturedReviewController::class, 'destroy']);
    Route::post('admin/featured-reviews/{featuredReview}/reorder', [FeaturedReviewController::class, 'reorder']);
    Route::get('admin/audit-log', [AuditLogController::class, 'index']);
    Route::get('admin/notification-logs', [NotificationLogController::class, 'index']);
    Route::get('admin/whatsapp-broadcasts', [WhatsAppBroadcastController::class, 'index']);
    Route::post('admin/whatsapp-broadcasts', [WhatsAppBroadcastController::class, 'store']);
    Route::get('admin/whatsapp-broadcasts/templates', [WhatsAppBroadcastController::class, 'templates']);
    Route::get('admin/whatsapp-broadcasts/users', [WhatsAppBroadcastController::class, 'users']);
    Route::get('admin/whatsapp-broadcasts/options', [WhatsAppBroadcastController::class, 'options']);
    Route::post('admin/whatsapp-broadcasts/preview', [WhatsAppBroadcastController::class, 'preview']);
    Route::get('admin/whatsapp-broadcasts/{broadcast}/logs', [WhatsAppBroadcastController::class, 'logs']);
    Route::get('admin/chat-unread-alerts', [ChatUnreadAlertController::class, 'index']);
    Route::get('admin/chat-unread-alerts/{alert}', [ChatUnreadAlertController::class, 'show']);
    // صفحة "لم يجدّدوا": الاشتراكات المنتهية وحالة متابعتها — stats قبل {renewal}
    Route::get('admin/subscription-renewals/stats', [SubscriptionRenewalController::class, 'stats']);
    Route::get('admin/subscription-renewals/export', [SubscriptionRenewalController::class, 'export']);
    Route::get('admin/subscription-renewals', [SubscriptionRenewalController::class, 'index']);
    Route::patch('admin/subscription-renewals/{renewal}', [SubscriptionRenewalController::class, 'update']);
    Route::patch('admin/subscription-renewals/students/{student}', [SubscriptionRenewalController::class, 'updateStudent']);
    // إحصائيات الزوار (GA4) — عدد الزوار، مصادرهم، أكثر الصفحات زيارة، الأجهزة
    Route::get('admin/visitor-analytics', [VisitorAnalyticsController::class, 'overview']);

    Route::get('import-batches', [ImportBatchController::class, 'index']);
    Route::get('import-batches/{importBatch}', [ImportBatchController::class, 'show']);
});
