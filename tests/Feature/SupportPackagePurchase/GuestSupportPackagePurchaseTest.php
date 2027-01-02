<?php

namespace Tests\Feature\SupportPackagePurchase;

use App\Models\AcademicSupporter;
use App\Models\PhoneVerification;
use App\Models\Student;
use App\Models\SupportPackage;
use App\Models\User;
use App\Services\PaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * شراء باقة دعم عبر رابط مشاركة بلا حساب: رمز واتساب يثبت رقم الزائر، ثم يُنشأ له حساب ظل
 * جامعي مباشرة (رابط الباقة لا يُشارَك أصلاً إلا مع طالب جامعي، قرار عمل) ويُكمَل نفس
 * مسار الشراء العادي (SupportPackagePurchaseService::initiate ثم Stripe Checkout).
 */
class GuestSupportPackagePurchaseTest extends TestCase
{
    use RefreshDatabase;

    private const MESSAGES_URL = 'https://graph.facebook.com/v21.0/123456789/messages';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'auth.phone_login.driver' => 'whatsapp',
            'services.whatsapp.enabled' => true,
            'services.whatsapp.token' => 'test-token',
            'services.whatsapp.phone_number_id' => '123456789',
            'services.whatsapp.graph_version' => 'v21.0',
            'services.whatsapp.otp_template' => 'login_code',
            'services.whatsapp.otp_language' => 'ar',
            'services.phone.default_region' => 'AE',
        ]);

        Http::fake([self::MESSAGES_URL => Http::response(['messages' => [['id' => 'wamid.1']]])]);

        $this->mock(PaymentService::class, function ($mock) {
            $mock->shouldReceive('createCheckoutSessionForSupportPackagePurchase')
                ->andReturn('https://checkout.stripe.test/session');
        });
    }

    public function test_guest_can_request_a_code_for_an_active_package(): void
    {
        $package = $this->activePackage();

        $this->postJson("/api/support-packages/{$package->id}/guest-purchase/code", [
            'phone' => '0501234567',
        ])->assertOk();

        $this->assertDatabaseHas('phone_verifications', [
            'purpose' => PhoneVerification::PURPOSE_GUEST_PURCHASE,
        ]);
    }

    public function test_guest_purchases_with_a_valid_code_and_gets_a_checkout_url(): void
    {
        $package = $this->activePackage();

        $this->postJson("/api/support-packages/{$package->id}/guest-purchase/code", [
            'phone' => '0501234567',
        ])->assertOk();

        $code = $this->latestCode();

        $response = $this->postJson("/api/support-packages/{$package->id}/guest-purchase", [
            'phone' => '0501234567',
            'code' => $code,
            'name' => 'زائر تجريبي',
        ])->assertStatus(201);

        $this->assertSame('https://checkout.stripe.test/session', $response->json('data.checkout_url'));

        $user = User::where('normalized_phone', '971501234567')->firstOrFail();
        $this->assertSame(User::ACCOUNT_GUEST, $user->account_type);
        $this->assertSame('student', $user->role);
        $this->assertNull($user->email);

        $student = Student::where('user_id', $user->id)->firstOrFail();
        $this->assertSame('university', $student->education_type);

        $this->assertDatabaseHas('support_package_purchases', [
            'student_id' => $student->id,
            'support_package_id' => $package->id,
            'status' => 'pending_payment',
        ]);
    }

    public function test_guest_purchase_reuses_an_existing_university_student_account_with_the_same_phone(): void
    {
        $package = $this->activePackage();

        $existingUser = User::factory()->create([
            'role' => 'student',
            'phone' => '+971501234567',
        ]);
        $existingStudent = Student::create(['user_id' => $existingUser->id, 'education_type' => 'university']);

        $this->postJson("/api/support-packages/{$package->id}/guest-purchase/code", [
            'phone' => '0501234567',
        ])->assertOk();

        $this->postJson("/api/support-packages/{$package->id}/guest-purchase", [
            'phone' => '0501234567',
            'code' => $this->latestCode(),
            'name' => 'اسم آخر',
        ])->assertStatus(201);

        $this->assertSame(1, User::where('normalized_phone', '971501234567')->count());
        $this->assertDatabaseHas('support_package_purchases', [
            'student_id' => $existingStudent->id,
            'support_package_id' => $package->id,
        ]);
    }

    /**
     * حساب موجود بنفس الرقم لكن غير جامعي: لا يُستبدل تصنيفه قسراً بـ"جامعي" لمجرد
     * الشراء عبر هذا المسار — الثقة بمشاركة الرابط مع جامعي فقط تخص الحساب الجديد
     * الذي ننشئه نحن، لا حساباً حقيقياً سابقاً بياناته معروفة أصلاً.
     */
    public function test_guest_purchase_is_rejected_for_an_existing_non_university_student(): void
    {
        $package = $this->activePackage();

        $existingUser = User::factory()->create([
            'role' => 'student',
            'phone' => '+971501234567',
        ]);
        Student::create(['user_id' => $existingUser->id, 'education_type' => 'school']);

        $this->postJson("/api/support-packages/{$package->id}/guest-purchase/code", [
            'phone' => '0501234567',
        ])->assertOk();

        $this->postJson("/api/support-packages/{$package->id}/guest-purchase", [
            'phone' => '0501234567',
            'code' => $this->latestCode(),
            'name' => 'اسم آخر',
        ])->assertStatus(422);

        $this->assertDatabaseMissing('support_package_purchases', ['support_package_id' => $package->id]);
    }

    /**
     * users.phone عليه قيد تفرّد حقيقي — لو الرقم لمعلم مثلاً، إنشاء حساب ظل جديد بنفس الرقم
     * كان سيفشل بخطأ قاعدة بيانات (500) بدل رسالة واضحة. راجع GuestSupportPackagePurchaseService::studentFor.
     */
    public function test_guest_purchase_is_rejected_when_the_phone_belongs_to_a_non_student_account(): void
    {
        $package = $this->activePackage();

        User::factory()->create(['role' => 'teacher', 'phone' => '+971501234567']);

        $this->postJson("/api/support-packages/{$package->id}/guest-purchase/code", [
            'phone' => '0501234567',
        ])->assertOk();

        $this->postJson("/api/support-packages/{$package->id}/guest-purchase", [
            'phone' => '0501234567',
            'code' => $this->latestCode(),
            'name' => 'اسم آخر',
        ])->assertStatus(422)->assertJsonValidationErrors(['phone']);

        $this->assertSame(1, User::where('normalized_phone', '971501234567')->count());
        $this->assertDatabaseMissing('support_package_purchases', ['support_package_id' => $package->id]);
    }

    public function test_guest_purchase_fails_with_a_wrong_code(): void
    {
        $package = $this->activePackage();

        $this->postJson("/api/support-packages/{$package->id}/guest-purchase/code", [
            'phone' => '0501234567',
        ])->assertOk();

        $this->postJson("/api/support-packages/{$package->id}/guest-purchase", [
            'phone' => '0501234567',
            'code' => '000000',
            'name' => 'زائر',
        ])->assertStatus(422);

        $this->assertDatabaseMissing('support_package_purchases', ['support_package_id' => $package->id]);
    }

    /**
     * الحساب الظل (guest) الناتج عن شراء الضيف بلا هذا الإصلاح لا طريقة لدخوله أبداً
     * (PhoneOtpService::loginCandidates يستثني حسابات الظل عمداً)، والتسجيل الحقيقي اللاحق
     * بنفس الرقم كان يُرفض بـ"الرقم مسجّل" (UniquePhone لا تستثني حسابات الظل) فيبقى الشراء
     * يتيماً للأبد. يتحقق هذا التست من السلسلة كاملة: تسجيل حقيقي لاحق بنفس الرقم يتحول
     * نفس الحساب (AuthService::createOrUpgradeGuestStudent) ويحتفظ بشرائه.
     */
    public function test_a_guest_purchaser_can_later_register_a_real_account_with_the_same_phone_and_keep_their_purchase(): void
    {
        $package = $this->activePackage();

        $this->postJson("/api/support-packages/{$package->id}/guest-purchase/code", [
            'phone' => '0501234567',
        ])->assertOk();

        $this->postJson("/api/support-packages/{$package->id}/guest-purchase", [
            'phone' => '0501234567',
            'code' => $this->latestCode(),
            'name' => 'زائر تجريبي',
        ])->assertStatus(201);

        $guestUser = User::where('normalized_phone', '971501234567')->firstOrFail();
        $guestStudent = Student::where('user_id', $guestUser->id)->firstOrFail();

        // صاحب الرقم فعلاً ينسى غالباً أن له "حساباً" — التسجيل الحقيقي يجب ألا يُرفض بـ"الرقم مأخوذ"
        $this->postJson('/api/auth/register/phone/code', ['phone' => '0501234567'])->assertOk();

        $response = $this->postJson('/api/auth/register/student', [
            'name' => 'اسمي الحقيقي',
            'phone' => '0501234567',
            'code' => $this->latestCodeFor(PhoneVerification::PURPOSE_REGISTER),
            'accept_policy' => true,
        ])->assertStatus(201);

        $this->assertSame(1, User::where('normalized_phone', '971501234567')->count());

        $upgradedUser = $response->json('data.user');
        $this->assertSame($guestUser->id, $upgradedUser['id']);
        $this->assertSame('اسمي الحقيقي', $upgradedUser['name']);

        $guestUser->refresh();
        $this->assertNotSame(User::ACCOUNT_GUEST, $guestUser->account_type);

        $this->assertDatabaseHas('support_package_purchases', [
            'student_id' => $guestStudent->id,
            'support_package_id' => $package->id,
        ]);
    }

    private function activePackage(): SupportPackage
    {
        $supporterUser = User::factory()->create(['role' => 'academic_support']);
        $supporter = AcademicSupporter::create(['user_id' => $supporterUser->id, 'status' => 'active']);

        return SupportPackage::create([
            'academic_supporter_id' => $supporter->id,
            'title' => 'باقة '.uniqid(),
            'tier' => 'basic',
            'description' => 'وصف',
            'student_price' => 1000,
            'supporter_profit_percent' => 30,
            'platform_margin_percent' => 70,
            'teacher_price' => 300,
            'platform_revenue' => 700,
            'status' => 'active',
        ]);
    }

    private function latestCode(): string
    {
        return $this->latestCodeFor(PhoneVerification::PURPOSE_GUEST_PURCHASE);
    }

    private function latestCodeFor(string $purpose): string
    {
        // الرمز الحقيقي غير مخزَّن (code_hash فقط) — نبني رمزاً جديداً ونستبدل الهاش به مباشرة
        $verification = PhoneVerification::where('purpose', $purpose)->latest('id')->firstOrFail();
        $code = '123456';
        $verification->update(['code_hash' => Hash::make($code)]);

        return $code;
    }
}
