<?php

namespace App\Services;

use App\Models\Student;
use App\Models\SupportPackage;
use App\Models\SupportPackagePurchase;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * شراء باقة دعم أكاديمي عبر رابط مشاركة بلا تسجيل دخول: يثبت الزائر رقمه برمز واتساب
 * (PhoneOtpService)، ثم يُستخدم حساب موجود بنفس الرقم إن وُجد، أو يُنشأ له حساب ظل
 * (account_type = guest) جديد — وفي الحالتين يُكمَل نفس مسار الشراء العادي حرفياً
 * (SupportPackagePurchaseService::initiate ثم Stripe Checkout).
 *
 * شرط "طالب جامعي" (SupportPackagePurchaseService::assertUniversityStudent) لا يُتحقَّق
 * منه هنا عمداً — رابط الباقة لا يُشارَك أصلاً إلا مع طالب جامعي فعلي (قرار عمل)، فيُضبَط
 * الحساب الجديد مباشرة على هذا الأساس بدل تصريح ذاتي قد يُهمَل أو تحقق مكرر لا طائل منه.
 */
class GuestSupportPackagePurchaseService
{
    public function __construct(
        private readonly PhoneOtpService $phoneOtp,
        private readonly SupportPackagePurchaseService $purchases,
        private readonly PaymentService $payments,
    ) {}

    public function sendCode(SupportPackage $supportPackage, string $phone, ?string $ip): void
    {
        $this->assertPurchasable($supportPackage);

        $this->phoneOtp->sendGuestPurchaseCode($phone, $ip);
    }

    /**
     * @return array{purchase: SupportPackagePurchase, checkout_url: string}
     */
    public function purchase(SupportPackage $supportPackage, string $phone, string $code, string $name, ?string $couponCode = null): array
    {
        $this->assertPurchasable($supportPackage);

        $normalized = $this->phoneOtp->verifyGuestPurchaseCode($phone, $code);

        $student = DB::transaction(fn () => $this->studentFor($normalized, $name));

        $purchase = $this->purchases->initiate($student, $supportPackage, $couponCode);
        $checkoutUrl = $this->payments->createCheckoutSessionForSupportPackagePurchase($purchase);

        return ['purchase' => $purchase, 'checkout_url' => $checkoutUrl];
    }

    /**
     * حساب طالب لهذا الرقم: حساب (حقيقي أو ظل) سابق بنفس الرقم إن وُجد، وإلا حساب ظل جديد بوضع "جامعي" مباشرة.
     * $normalizedPhone بصيغة +971… (كما تعيدها verifyGuestPurchaseCode) — normalized_phone مخزَّن بلا + (راجع User::booted).
     * users.phone عليه قيد تفرّد (unique) على مستوى القاعدة — لو الرقم لحساب بدور غير طالب (معلم/داعم/أدمن)
     * فلا يصح إنشاء حساب ظل جديد بنفس الرقم (كان سيفشل بخطأ قاعدة بيانات)، فنرفضه برسالة واضحة بدلاً من ذلك.
     */
    private function studentFor(string $normalizedPhone, string $name): Student
    {
        $existing = User::where('normalized_phone', ltrim($normalizedPhone, '+'))
            ->lockForUpdate()
            ->first();

        if ($existing && $existing->role !== 'student') {
            throw ValidationException::withMessages([
                'phone' => ['هذا الرقم مرتبط بحساب آخر على المنصة — استخدم رقم هاتف مختلفاً للشراء'],
            ]);
        }

        if ($existing) {
            return $existing->loadMissing('student')->student
                ?? Student::create(['user_id' => $existing->id, 'education_type' => 'university']);
        }

        $user = User::create([
            'name' => $name,
            'email' => null,
            'phone' => $normalizedPhone,
            'role' => 'student',
            'account_type' => User::ACCOUNT_GUEST,
            'password' => null,
        ]);

        return Student::create(['user_id' => $user->id, 'education_type' => 'university']);
    }

    private function assertPurchasable(SupportPackage $supportPackage): void
    {
        if ($supportPackage->status !== 'active') {
            throw ValidationException::withMessages([
                'support_package' => ['هذه الباقة غير متاحة للشراء حالياً'],
            ]);
        }
    }
}
