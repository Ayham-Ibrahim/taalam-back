<?php

namespace Tests\Feature\Teacher;

use App\Models\AvailabilitySlot;
use App\Models\Curriculum;
use App\Models\Language;
use App\Models\Subject;
use App\Models\Teacher;
use App\Models\User;
use App\Notifications\AccountCreatedByAdmin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AdminCreatesTeacherAccountTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_creates_teacher_account_with_password_and_teacher_logs_in_immediately(): void
    {
        Notification::fake();

        $admin = User::factory()->admin()->create();
        $adminToken = $admin->createToken('t')->plainTextToken;

        $create = $this->as($adminToken)->postJson('/api/teachers/create-account', [
            'name' => 'أستاذ سالم',
            'email' => 'salem@example.com',
            'teacher_type' => 'school',
            'password' => 'Password123!',
        ]);

        $create->assertStatus(201);
        $this->assertDatabaseHas('teachers', ['status' => 'active_unverified', 'teacher_type' => 'school']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'teacher.account_created']);
        $this->assertDatabaseHas('users', ['email' => 'salem@example.com', 'is_active' => true]);

        $teacherUser = User::where('email', 'salem@example.com')->firstOrFail();
        Notification::assertSentTo($teacherUser, AccountCreatedByAdmin::class);
        // مسار database غير مستخدَم عمداً — كلمة المرور نص صريح، لا تُخزَّن في notifications الدائمة
        $this->assertSame(0, $teacherUser->notifications()->count());
        $this->assertDatabaseHas('notification_logs', ['event' => 'teacher.account_created', 'channel' => 'email']);

        // لا خطوة قبول دعوة — الدخول فوري بنفس كلمة المرور التي وضعها الأدمن
        $login = $this->postJson('/api/auth/login', ['email' => 'salem@example.com', 'password' => 'Password123!']);
        $login->assertStatus(200);
        $login->assertJsonPath('data.user.teacher.status', 'active_unverified');
        $teacherToken = $login->json('data.token');

        $teacher = Teacher::where('user_id', $teacherUser->id)->firstOrFail();

        $subject = Subject::create(['code' => 'math', 'name_ar' => 'رياضيات', 'education_type' => 'school']);
        $curriculum = Curriculum::create(['code' => 'national', 'name_ar' => 'وطني']);
        $language = Language::create(['code' => 'ar', 'name_ar' => 'العربية']);

        $this->as($teacherToken)->putJson("/api/teachers/{$teacher->id}", [
            'bio' => 'مدرس رياضيات',
            'subject_ids' => [$subject->id],
            'curriculum_ids' => [$curriculum->id],
            'language_ids' => [$language->id],
        ])->assertStatus(200);
        $this->fillRequiredProfile($teacher);

        Storage::fake('local');
        foreach (['identity', 'academic', 'experience'] as $type) {
            $this->as($teacherToken)->post("/api/teachers/{$teacher->id}/verification-documents", [
                'type' => $type,
                'file' => UploadedFile::fake()->create("{$type}.pdf", 50, 'application/pdf'),
            ])->assertStatus(201);
        }

        $submit = $this->as($teacherToken)->postJson("/api/teachers/{$teacher->id}/submit-for-verification");
        $submit->assertStatus(200);
        $this->assertDatabaseHas('teachers', ['id' => $teacher->id, 'status' => 'pending_verification']);
    }

    /**
     * فاليديشن صارم على مستوى الباك اند أيضاً — الفرونت إند يمنع كتابة أرقام
     * في حقل الاسم وحروف في حقل الهاتف أصلاً، لكن طلب API مباشر (يتجاوز
     * الفرونت إند) يجب أن يُرفَض هنا أيضاً وإلا فالقيد شكلي لا فعلي.
     */
    public function test_name_with_digits_is_rejected(): void
    {
        $admin = User::factory()->admin()->create();
        $adminToken = $admin->createToken('t')->plainTextToken;

        $response = $this->as($adminToken)->postJson('/api/teachers/create-account', [
            'name' => 'أستاذ سالم2', 'email' => 'salem2@example.com', 'teacher_type' => 'school', 'password' => 'Password123!',
        ]);

        $response->assertStatus(422)->assertJsonValidationErrors('name');
    }

    public function test_phone_with_letters_is_rejected(): void
    {
        $admin = User::factory()->admin()->create();
        $adminToken = $admin->createToken('t')->plainTextToken;

        $response = $this->as($adminToken)->postJson('/api/teachers/create-account', [
            'name' => 'أستاذ سالم', 'email' => 'salem3@example.com', 'teacher_type' => 'school',
            'password' => 'Password123!', 'phone' => '+966abc12345',
        ]);

        $response->assertStatus(422)->assertJsonValidationErrors('phone');
    }

    public function test_valid_name_and_phone_are_accepted(): void
    {
        $admin = User::factory()->admin()->create();
        $adminToken = $admin->createToken('t')->plainTextToken;

        $response = $this->as($adminToken)->postJson('/api/teachers/create-account', [
            'name' => "محمد-عبدالله سالم", 'email' => 'salem4@example.com', 'teacher_type' => 'school',
            'password' => 'Password123!', 'phone' => '+966512345678',
        ]);

        $response->assertStatus(201);
    }

    public function test_non_admin_cannot_create_a_teacher_account(): void
    {
        $studentUser = User::factory()->student()->create();
        $token = $studentUser->createToken('t')->plainTextToken;

        $response = $this->as($token)->postJson('/api/teachers/create-account', [
            'name' => 'أستاذ', 'email' => 'x@example.com', 'teacher_type' => 'school', 'password' => 'Password123!',
        ]);

        $response->assertStatus(403);
    }

    /** الحقول الإلزامية الجديدة للمعلم المدرسي قبل الإرسال للمراجعة (TeacherService::missingForVerification) */
    private function fillRequiredProfile(Teacher $teacher): void
    {
        $subject = Subject::firstOrCreate(['code' => 'required-subject'], ['name_ar' => 'مادة', 'education_type' => 'school']);
        $curriculum = Curriculum::firstOrCreate(['code' => 'required-curriculum'], ['name_ar' => 'منهج']);
        $teacher->subjects()->syncWithoutDetaching([$subject->id]);
        $teacher->curricula()->syncWithoutDetaching([$curriculum->id]);
        $language = Language::firstOrCreate(['code' => 'xx'], ['name_ar' => 'لغة']);
        $teacher->languages()->syncWithoutDetaching([$language->id]);
        $teacher->update(['grades' => [10], 'qualifications' => ['bachelor'], 'experience_years' => '1_3']);
        AvailabilitySlot::firstOrCreate(['teacher_id' => $teacher->id, 'day_of_week' => 1]);
    }
}
