<?php

namespace Tests\Feature\Auth;

use App\Models\PhoneVerification;
use App\Models\User;
use App\Notifications\AccountCreatedByAdmin;
use App\Rules\UniquePhone;
use App\Services\PhoneOtpService;
use App\Services\StudentService;
use App\Support\PhoneNormalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

/**
 * دخول الطالب والمعلم برقم هاتفه ورمز واتساب — الرمز لا يُرسل إلا لرقم طالب أو معلم مسجل، والرقم غير
 * المسجل يُرفض بسبب ثابت يوجّه به الفرونت، والرقم لا يتغير من الملف الشخصي إلا بإثبات ملكية الرقم الجديد،
 * والحساب القديم بلا رقم يربط رقمه ببريده وكلمة مروره.
 */
class PhoneLoginTest extends TestCase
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
    }

    public function test_login_options_follow_the_configuration(): void
    {
        $this->getJson('/api/auth/login-options')->assertOk()->assertJsonPath('data.phone_login', true);

        config(['services.whatsapp.otp_template' => null]);
        $this->getJson('/api/auth/login-options')->assertOk()->assertJsonPath('data.phone_login', false);

        config(['services.whatsapp.otp_template' => 'login_code', 'services.whatsapp.enabled' => false]);
        $this->getJson('/api/auth/login-options')->assertOk()->assertJsonPath('data.phone_login', false);
    }

    public function test_sends_the_authentication_template_to_a_student_in_any_number_format(): void
    {
        User::factory()->student()->create(['phone' => '+971501234567']);

        $this->postJson('/api/auth/phone/code', ['phone' => '050 123 4567'])->assertOk();

        Http::assertSent(function (Request $request) {
            $template = $request->data()['template'];

            return $request->data()['to'] === '971501234567'
                && $template['name'] === 'login_code'
                && $template['language'] === ['code' => 'ar']
                && $template['components'][0]['type'] === 'body'
                && $template['components'][1] === [
                    'type' => 'button',
                    'sub_type' => 'url',
                    'index' => '0',
                    'parameters' => [['type' => 'text', 'text' => $template['components'][0]['parameters'][0]['text']]],
                ];
        });
    }

    public function test_unknown_and_admin_numbers_are_told_they_have_no_account_and_nothing_is_sent(): void
    {
        User::factory()->admin()->create(['phone' => '+971501111111']);

        foreach (['+971502222222', '+971501111111'] as $phone) {
            $this->postJson('/api/auth/phone/code', ['phone' => $phone])
                ->assertStatus(422)
                ->assertJsonPath('reason', PhoneOtpService::REASON_NOT_REGISTERED)
                ->assertJsonValidationErrors('phone');
        }

        Http::assertNothingSent();
        $this->assertSame(0, PhoneVerification::count());
    }

    public function test_a_failed_whatsapp_send_is_reported_to_the_user(): void
    {
        User::factory()->student()->create(['phone' => '+971501234567']);
        // نسخة جديدة لا تحمل رد النجاح المسجّل في setUp — أول تطابق هو الذي يُستعمل
        Http::swap(new HttpFactory);
        Http::fake([self::MESSAGES_URL => Http::response(['error' => ['message' => 'bad number']], 400)]);

        $this->postJson('/api/auth/phone/code', ['phone' => '+971501234567'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('phone');
    }

    public function test_student_logs_in_with_the_code(): void
    {
        $student = User::factory()->student()->create(['phone' => '0501234567']);

        $code = $this->requestCode('+971501234567');

        $this->postJson('/api/auth/phone/login', ['phone' => '00971501234567', 'code' => $code])
            ->assertOk()
            ->assertJsonPath('data.user.id', $student->id)
            ->assertJsonStructure(['data' => ['user', 'token']]);

        $this->assertNotNull($student->fresh()->last_login_at);

        // الرمز يُستهلك مرة واحدة
        $this->postJson('/api/auth/phone/login', ['phone' => '+971501234567', 'code' => $code])
            ->assertStatus(422)
            ->assertJsonValidationErrors('code');
    }

    public function test_wrong_codes_burn_the_code_after_max_attempts(): void
    {
        User::factory()->student()->create(['phone' => '+971501234567']);
        $code = $this->requestCode('+971501234567');
        $wrong = $code === '111111' ? '222222' : '111111';

        for ($i = 0; $i < PhoneVerification::MAX_ATTEMPTS; $i++) {
            $this->postJson('/api/auth/phone/login', ['phone' => '+971501234567', 'code' => $wrong])->assertStatus(422);
        }

        $this->postJson('/api/auth/phone/login', ['phone' => '+971501234567', 'code' => $code])
            ->assertStatus(422)
            ->assertJsonPath('errors.code.0', 'رمز التحقق منتهٍ أو غير موجود — اطلب رمزاً جديداً');
    }

    public function test_resend_has_a_cooldown(): void
    {
        User::factory()->student()->create(['phone' => '+971502222222']);

        $this->postJson('/api/auth/phone/code', ['phone' => '+971502222222'])->assertOk();
        $this->postJson('/api/auth/phone/code', ['phone' => '+971502222222'])->assertStatus(422)->assertJsonValidationErrors('phone');

        $this->travel(61)->seconds();
        $this->postJson('/api/auth/phone/code', ['phone' => '+971502222222'])->assertOk();
    }

    public function test_invalid_numbers_are_rejected(): void
    {
        $this->postJson('/api/auth/phone/code', ['phone' => '+97112'])->assertStatus(422)->assertJsonValidationErrors('phone');
    }

    public function test_sending_is_refused_while_phone_login_is_disabled(): void
    {
        config(['services.whatsapp.enabled' => false]);
        User::factory()->student()->create(['phone' => '+971501234567']);

        $this->postJson('/api/auth/phone/code', ['phone' => '+971501234567'])->assertStatus(422);
        Http::assertNothingSent();
    }

    public function test_inactive_student_cannot_log_in(): void
    {
        User::factory()->student()->create(['phone' => '+971501234567', 'is_active' => false]);
        $code = $this->requestCode('+971501234567');

        $this->postJson('/api/auth/phone/login', ['phone' => '+971501234567', 'code' => $code])
            ->assertStatus(422)
            ->assertJsonPath('errors.phone.0', 'هذا الحساب معطّل، يرجى التواصل مع الإدارة');
    }

    public function test_a_number_shared_inside_one_family_logs_into_the_primary_account(): void
    {
        $primary = User::factory()->student()->create(['phone' => '0501234567']);
        // رقم مكرر من قبل التوحيد — بصيغة أخرى
        User::factory()->student()->create(['phone' => '+971501234567', 'primary_user_id' => $primary->id, 'email' => null]);

        $code = $this->requestCode('+971501234567');

        $this->postJson('/api/auth/phone/login', ['phone' => '+971501234567', 'code' => $code])
            ->assertOk()
            ->assertJsonPath('data.user.id', $primary->id);
    }

    public function test_a_number_shared_by_unrelated_accounts_lets_the_owner_pick_the_account(): void
    {
        $first = User::factory()->student()->create(['phone' => '0501234567']);
        $second = User::factory()->teacher()->create(['phone' => '+971501234567']);

        $code = $this->requestCode('+971501234567');

        // لا توكن قبل الاختيار، ولا بريد ولا رقم للحسابات في القائمة
        $response = $this->postJson('/api/auth/phone/login', ['phone' => '+971501234567', 'code' => $code])
            ->assertOk()
            ->assertJsonMissingPath('data.token')
            ->assertJsonCount(2, 'data.choices')
            ->assertJsonPath('data.choices.0.id', $first->id)
            ->assertJsonPath('data.choices.1.id', $second->id)
            ->assertJsonPath('data.choices.1.role', 'teacher')
            ->assertJsonMissingPath('data.choices.0.email')
            ->assertJsonMissingPath('data.choices.0.phone');

        $ticket = $response->json('data.ticket');

        $this->postJson('/api/auth/phone/login/choose', ['ticket' => $ticket, 'user_id' => $second->id])
            ->assertOk()
            ->assertJsonPath('data.user.id', $second->id)
            ->assertJsonStructure(['data' => ['token']]);

        // التذكرة لمرة واحدة
        $this->postJson('/api/auth/phone/login/choose', ['ticket' => $ticket, 'user_id' => $first->id])
            ->assertStatus(422)
            ->assertJsonValidationErrors('ticket');
    }

    public function test_the_choice_ticket_only_opens_the_accounts_it_listed(): void
    {
        User::factory()->student()->create(['phone' => '0501234567']);
        User::factory()->student()->create(['phone' => '+971501234567']);
        $stranger = User::factory()->student()->create(['phone' => '+971507654321']);

        $ticket = $this->postJson('/api/auth/phone/login', ['phone' => '+971501234567', 'code' => $this->requestCode('+971501234567')])
            ->json('data.ticket');

        $this->postJson('/api/auth/phone/login/choose', ['ticket' => $ticket, 'user_id' => $stranger->id])
            ->assertStatus(422)
            ->assertJsonValidationErrors('ticket');

        $this->postJson('/api/auth/phone/login/choose', ['ticket' => str_repeat('a', 64), 'user_id' => $stranger->id])
            ->assertStatus(422)
            ->assertJsonValidationErrors('ticket');
    }

    public function test_sibling_with_own_number_logs_into_their_own_account(): void
    {
        $primary = User::factory()->student()->create(['phone' => '+971501234567']);
        $sibling = User::factory()->student()->create(['phone' => '+971507654321', 'primary_user_id' => $primary->id, 'email' => null]);

        $code = $this->requestCode('+971507654321');

        $this->postJson('/api/auth/phone/login', ['phone' => '+971507654321', 'code' => $code])
            ->assertOk()
            ->assertJsonPath('data.user.id', $sibling->id);
    }

    public function test_login_returns_the_family_accounts_to_pick_from_and_switches_to_the_chosen_one(): void
    {
        $primary = User::factory()->student()->create(['phone' => '+971501234567']);
        $sibling = User::factory()->student()->create(['primary_user_id' => $primary->id, 'email' => null, 'phone' => null]);
        User::factory()->student()->create(['primary_user_id' => $primary->id, 'email' => null, 'phone' => null, 'is_active' => false]);

        $code = $this->requestCode('+971501234567');

        $response = $this->postJson('/api/auth/phone/login', ['phone' => '+971501234567', 'code' => $code])
            ->assertOk()
            ->assertJsonPath('data.user.id', $primary->id)
            ->assertJsonCount(2, 'data.accounts')
            ->assertJsonPath('data.accounts.0.id', $primary->id)
            ->assertJsonPath('data.accounts.0.is_current', true)
            ->assertJsonPath('data.accounts.1.id', $sibling->id);

        $this->withToken($response->json('data.token'))
            ->postJson("/api/me/switch-account/{$sibling->id}")
            ->assertOk()
            ->assertJsonPath('data.user.id', $sibling->id);
    }

    public function test_login_without_siblings_returns_no_account_list(): void
    {
        User::factory()->student()->create(['phone' => '+971501234567']);
        $code = $this->requestCode('+971501234567');

        $this->postJson('/api/auth/phone/login', ['phone' => '+971501234567', 'code' => $code])
            ->assertOk()
            ->assertJsonPath('data.accounts', null);
    }

    public function test_sibling_is_added_without_a_password_while_phone_login_is_on(): void
    {
        $primary = User::factory()->student()->create(['phone' => '+971501234567'])->fresh();
        $payload = ['name' => 'أخ', 'education_type' => 'training', 'course_field_id' => \App\Models\CourseField::create(['code' => 'sib-field', 'name_ar' => 'مجال'])->id, 'level' => 'beginner'];

        $this->actingAs($primary)->postJson('/api/me/siblings', $payload)->assertCreated();
        $this->assertNull($primary->siblingAccounts()->first()->password);

        config(['services.whatsapp.enabled' => false]);
        $this->actingAs($primary)->postJson('/api/me/siblings', $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors('password');
    }

    public function test_student_with_a_phone_cannot_log_in_by_email_while_phone_login_is_on(): void
    {
        $student = User::factory()->student()->create(['phone' => '0501234567']);

        $this->postJson('/api/auth/login', ['email' => $student->email, 'password' => 'password'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('email');

        // كلمة مرور خاطئة تبقى "بيانات غير صحيحة" — الرسالة لا تكشف أن البريد لطالب
        $this->postJson('/api/auth/login', ['email' => $student->email, 'password' => 'wrong-password'])
            ->assertStatus(422)
            ->assertJsonPath('errors.email.0', 'بيانات الدخول غير صحيحة');

        config(['services.whatsapp.enabled' => false]);
        $this->postJson('/api/auth/login', ['email' => $student->email, 'password' => 'password'])->assertOk();
    }

    public function test_teacher_logs_in_with_the_code_and_not_by_email(): void
    {
        $teacher = User::factory()->teacher()->create(['phone' => '0501234567']);

        $code = $this->requestCode('+971501234567');

        $this->postJson('/api/auth/phone/login', ['phone' => '+971501234567', 'code' => $code])
            ->assertOk()
            ->assertJsonPath('data.user.id', $teacher->id);

        $this->postJson('/api/auth/login', ['email' => $teacher->email, 'password' => 'password'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('email');
    }

    public function test_email_login_stays_open_for_admins_and_users_who_cannot_use_a_phone(): void
    {
        $admin = User::factory()->admin()->create(['phone' => '+971501111111']);
        $teacherWithoutPhone = User::factory()->teacher()->create(['phone' => null]);
        $withoutPhone = User::factory()->student()->create(['phone' => null]);
        // رقم مكرر قديماً بين عائلتين — يدخل بالهاتف باختيار حسابه، ويبقى له البريد أيضاً
        $duplicate = User::factory()->student()->create(['phone' => '0501234567']);
        User::factory()->student()->create(['phone' => '+971501234567']);

        foreach ([$admin, $teacherWithoutPhone, $withoutPhone, $duplicate] as $user) {
            $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'password'])->assertOk();
        }
    }

    public function test_student_cannot_change_the_phone_from_the_profile_while_phone_login_is_on(): void
    {
        $student = User::factory()->student()->create(['phone' => '+971501234567']);

        $this->actingAs($student)
            ->putJson('/api/me/profile', ['name' => 'طالب', 'phone' => '+971507654321'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('phone');

        // نفس الرقم بصيغة أخرى ليس تغييراً، ولا يُعاد حفظه
        $this->actingAs($student)
            ->putJson('/api/me/profile', ['name' => 'طالب', 'phone' => '0501234567'])
            ->assertOk();
        $this->assertSame('+971501234567', $student->fresh()->phone);

        // إغفال الحقل لا يمسح الرقم
        $this->actingAs($student)->putJson('/api/me/profile', ['name' => 'طالب'])->assertOk();
        $this->assertSame('+971501234567', $student->fresh()->phone);
    }

    /** إعدادات الطالب: بريد اختياري بدل واتساب — يُحفظ في users، وإغفال واتساب لا يمسحه */
    public function test_student_without_email_adds_one_from_settings_and_whatsapp_is_kept(): void
    {
        $student = User::factory()->student()->create([
            'phone' => '+971501234567', 'email' => null, 'whatsapp' => '+971509999999',
        ]);

        $this->actingAs($student)
            ->putJson('/api/me/profile', ['name' => 'طالب', 'email' => 'student@example.com', 'gender' => 'male'])
            ->assertOk()
            ->assertJsonPath('data.email', 'student@example.com');

        $this->assertDatabaseHas('users', [
            'id' => $student->id,
            'email' => 'student@example.com',
            'whatsapp' => '+971509999999',
            'phone' => '+971501234567',
        ]);

        // يعدّله لاحقاً، وإرسال بريده نفسه ليس تكراراً، والفراغ لا يمسحه
        $this->actingAs($student->fresh())
            ->putJson('/api/me/profile', ['name' => 'طالب', 'email' => 'other@example.com'])
            ->assertOk();
        $this->assertSame('other@example.com', $student->fresh()->email);

        $this->actingAs($student->fresh())
            ->putJson('/api/me/profile', ['name' => 'طالب', 'email' => 'other@example.com'])
            ->assertOk();

        $this->actingAs($student->fresh())->putJson('/api/me/profile', ['name' => 'طالب', 'email' => null])->assertOk();
        $this->assertSame('other@example.com', $student->fresh()->email);

        // بريد حساب آخر مرفوض
        User::factory()->create(['email' => 'taken@example.com']);
        $this->actingAs($student->fresh())
            ->putJson('/api/me/profile', ['name' => 'طالب', 'email' => 'taken@example.com'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('email');
    }

    public function test_student_changes_the_phone_by_confirming_the_new_number(): void
    {
        $student = User::factory()->student()->create(['phone' => '+971501234567']);

        $this->actingAs($student)->postJson('/api/me/phone/code', ['phone' => '0507654321'])->assertOk();
        $code = $this->lastSentCode();

        $this->actingAs($student)
            ->putJson('/api/me/phone', ['phone' => '0507654321', 'code' => $code])
            ->assertOk()
            ->assertJsonPath('data.phone', '+971507654321');

        $this->assertSame('971507654321', $student->fresh()->normalized_phone);
    }

    public function test_phone_change_rejects_a_number_used_by_another_account(): void
    {
        User::factory()->teacher()->create(['phone' => '0507654321']);
        $student = User::factory()->student()->create(['phone' => '+971501234567']);

        $this->actingAs($student)
            ->postJson('/api/me/phone/code', ['phone' => '+971507654321'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('phone');

        Http::assertNothingSent();
    }

    public function test_unique_phone_compares_normalized_numbers(): void
    {
        $user = User::factory()->create(['phone' => '0501234567']);

        $this->assertTrue(Validator::make(['phone' => '+971 50 123 4567'], ['phone' => [new UniquePhone]])->fails());
        $this->assertFalse(Validator::make(['phone' => '+971 50 123 4567'], ['phone' => [new UniquePhone($user->id)]])->fails());
        $this->assertFalse(Validator::make(['phone' => '+963944123456'], ['phone' => [new UniquePhone]])->fails());
    }

    public function test_a_legacy_duplicate_does_not_block_saving_the_current_number(): void
    {
        User::factory()->student()->create(['phone' => '+971501234567']);
        $student = User::factory()->student()->create(['phone' => '0501234567']);
        config(['services.whatsapp.enabled' => false]);

        $this->actingAs($student)
            ->putJson('/api/me/profile', ['name' => 'اسم جديد', 'phone' => '0501234567'])
            ->assertOk();

        $this->assertSame('اسم جديد', $student->fresh()->name);
    }

    public function test_log_driver_is_refused_outside_local_environments(): void
    {
        config(['auth.phone_login.driver' => 'log']);
        $this->assertTrue(app(PhoneOtpService::class)->enabled());

        $this->app['env'] = 'staging';
        $this->assertFalse(app(PhoneOtpService::class)->enabled());
        $this->app['env'] = 'testing';
    }

    public function test_phone_normalizer_reads_each_number_in_its_own_country(): void
    {
        $this->assertSame('971501234567', PhoneNormalizer::toInternational('0501234567'));
        $this->assertSame('963944123456', PhoneNormalizer::toInternational('+963 944 123 456'));
        $this->assertSame('963944123456', PhoneNormalizer::toInternational('00963944123456'));
        $this->assertSame('966501234567', PhoneNormalizer::toInternational('0501234567', 'SA'));
        $this->assertNull(PhoneNormalizer::toInternational('12'));
        $this->assertNull(PhoneNormalizer::toInternational(null));
    }

    /** أرقام قديمة لمعلمين من سوريا ومصر حُفظت محلية أو برمز دولة بلا + — لا تصلح بالإمارات فتُقرأ بشكلها */
    public function test_legacy_syrian_and_egyptian_numbers_are_normalized(): void
    {
        $this->assertSame('963944123456', PhoneNormalizer::toInternational('0944123456'));
        $this->assertSame('963944123456', PhoneNormalizer::toInternational('944123456'));
        $this->assertSame('963944123456', PhoneNormalizer::toInternational('963944123456'));
        $this->assertSame('201012345678', PhoneNormalizer::toInternational('01012345678'));
        $this->assertSame('201012345678', PhoneNormalizer::toInternational('1012345678'));
        $this->assertSame('201012345678', PhoneNormalizer::toInternational('201012345678'));
        // الإماراتي المحلي يبقى إماراتياً، والدولة الصريحة من المستدعي لا تُخمَّن
        $this->assertSame('971501234567', PhoneNormalizer::toInternational('971501234567'));
        $this->assertNull(PhoneNormalizer::toInternational('0944123456', 'SA'));
        $this->assertNull(PhoneNormalizer::toInternational('0000000000000'));
    }

    public function test_register_code_for_a_registered_number_points_to_login(): void
    {
        User::factory()->teacher()->create(['phone' => '0501234567']);

        $this->postJson('/api/auth/register/phone/code', ['phone' => '+971501234567'])
            ->assertStatus(422)
            ->assertJsonPath('reason', PhoneOtpService::REASON_REGISTERED);
        Http::assertNothingSent();
    }

    public function test_student_registers_by_phone_and_logs_in_with_it(): void
    {
        $this->postJson('/api/auth/register/phone/code', ['phone' => '0501234567'])->assertOk();

        $this->postJson('/api/auth/register/student', [
            'name' => 'طالب جديد',
            'phone' => '0501234567',
            'code' => $this->lastSentCode(),
            'accept_policy' => true,
        ])->assertCreated();

        $user = User::where('normalized_phone', '971501234567')->firstOrFail();
        $this->assertNull($user->email);

        $this->travel(61)->seconds();
        $code = $this->requestCode('+971501234567');
        $this->postJson('/api/auth/phone/login', ['phone' => '+971501234567', 'code' => $code])
            ->assertOk()
            ->assertJsonPath('data.user.id', $user->id);
    }

    public function test_teacher_registers_with_a_verified_phone_and_no_email_or_password(): void
    {
        $payload = [
            'name' => 'معلم جديد',
            'phone' => '0501234567',
            'teacher_type' => 'school',
            'accept_policy' => true,
        ];

        // بلا رمز يُرفض — الرقم وسيلة دخوله
        $this->postJson('/api/auth/register/teacher', $payload)->assertStatus(422)->assertJsonValidationErrors('code');

        $this->postJson('/api/auth/register/phone/code', ['phone' => '0501234567'])->assertOk();
        $this->postJson('/api/auth/register/teacher', [...$payload, 'code' => $this->lastSentCode()])->assertCreated();

        $teacher = User::where('normalized_phone', '971501234567')->firstOrFail();
        $this->assertSame('teacher', $teacher->role);
        $this->assertNull($teacher->email);
        $this->assertNull($teacher->password);
        $this->assertTrue(app(PhoneOtpService::class)->requiresPhoneLogin($teacher));
    }

    public function test_legacy_account_without_a_phone_links_a_number_and_then_logs_in_with_it(): void
    {
        $teacher = User::factory()->teacher()->create(['phone' => null]);
        $credentials = ['email' => $teacher->email, 'password' => 'password', 'phone' => '0501234567'];

        // كلمة مرور خاطئة تُرفض قبل إرسال أي رمز
        $this->postJson('/api/auth/phone/link/code', [...$credentials, 'password' => 'wrong'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('email');
        Http::assertNothingSent();

        $this->postJson('/api/auth/phone/link/code', $credentials)->assertOk();

        $this->postJson('/api/auth/phone/link', [...$credentials, 'code' => $this->lastSentCode()])
            ->assertOk()
            ->assertJsonPath('data.user.id', $teacher->id)
            ->assertJsonStructure(['data' => ['user', 'token']]);

        $this->assertSame('971501234567', $teacher->fresh()->normalized_phone);

        // صار يدخل برقمه، فلا يربط رقماً آخر
        $this->postJson('/api/auth/phone/link/code', [...$credentials, 'phone' => '0507654321'])
            ->assertStatus(422)
            ->assertJsonPath('reason', PhoneOtpService::REASON_USES_PHONE_LOGIN);
    }

    public function test_linking_refuses_a_number_owned_by_another_account_and_admins(): void
    {
        User::factory()->student()->create(['phone' => '+971501234567']);
        $legacy = User::factory()->student()->create(['phone' => null]);
        $admin = User::factory()->admin()->create(['phone' => null]);
        $inactive = User::factory()->student()->create(['phone' => null, 'is_active' => false]);

        $this->postJson('/api/auth/phone/link/code', ['email' => $inactive->email, 'password' => 'password', 'phone' => '0509999999'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('email');

        $this->postJson('/api/auth/phone/link/code', ['email' => $legacy->email, 'password' => 'password', 'phone' => '0501234567'])
            ->assertStatus(422)
            ->assertJsonPath('reason', PhoneOtpService::REASON_REGISTERED);

        $this->postJson('/api/auth/phone/link/code', ['email' => $admin->email, 'password' => 'password', 'phone' => '0507654321'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('email');

        Http::assertNothingSent();
    }

    public function test_admin_creates_student_and_teacher_accounts_by_phone_only(): void
    {
        Notification::fake();
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->postJson('/api/students/create-account', ['name' => 'طالب', 'phone' => '0501234567'])
            ->assertStatus(201);
        $student = User::where('role', 'student')->sole();
        $this->assertSame('+971501234567', $student->phone);
        $this->assertNull($student->email);
        $this->assertNull($student->password);

        // البريد وكلمة المرور يُتجاهلان ولو أُرسلا — الدخول بالرقم وحده
        $this->actingAs($admin)->postJson('/api/teachers/create-account', [
            'name' => 'معلم', 'phone' => '+971507654321', 'teacher_type' => 'school',
            'email' => 'teacher@example.com', 'password' => 'Password123!',
        ])->assertStatus(201);
        $teacher = User::where('role', 'teacher')->sole();
        $this->assertNull($teacher->email);
        $this->assertNull($teacher->password);

        $this->requestCode('+971507654321');
        $this->postJson('/api/auth/phone/login', ['phone' => '+971507654321', 'code' => $this->lastSentCode()])->assertOk();
    }

    public function test_admin_account_by_phone_requires_a_valid_unused_number(): void
    {
        $admin = User::factory()->admin()->create();
        User::factory()->student()->create(['phone' => '+971501234567']);

        $this->actingAs($admin)->postJson('/api/students/create-account', ['name' => 'طالب'])
            ->assertStatus(422)->assertJsonValidationErrors('phone');
        $this->actingAs($admin)->postJson('/api/students/create-account', ['name' => 'طالب', 'phone' => '12345'])
            ->assertStatus(422)->assertJsonValidationErrors('phone');
        $this->actingAs($admin)->postJson('/api/teachers/create-account', ['name' => 'معلم', 'phone' => '0501234567', 'teacher_type' => 'school'])
            ->assertStatus(422)->assertJsonValidationErrors('phone');
    }

    public function test_imported_account_with_a_phone_gets_phone_login_instructions_not_a_password(): void
    {
        Notification::fake();
        $admin = User::factory()->admin()->create();

        $student = app(StudentService::class)->createByAdmin(
            ['name' => 'طالب', 'email' => 'imported@example.com', 'phone' => '0501234567', 'password' => 'Password123!'],
            $admin,
        );

        Notification::assertSentTo($student->user, AccountCreatedByAdmin::class, function (AccountCreatedByAdmin $notification) use ($student) {
            $lines = implode("\n", $notification->toMail($student->user)->introLines);

            return str_contains($lines, '+971501234567') && ! str_contains($lines, 'Password123!');
        });
    }

    private function requestCode(string $phone): string
    {
        $this->postJson('/api/auth/phone/code', ['phone' => $phone])->assertOk();

        return $this->lastSentCode();
    }

    private function lastSentCode(): string
    {
        $recorded = Http::recorded();
        $this->assertNotEmpty($recorded, 'لم يُرسل أي رمز');

        return $recorded->last()[0]->data()['template']['components'][0]['parameters'][0]['text'];
    }
}
