<?php

namespace App\Services;

use App\Models\Student;
use App\Models\User;
use App\Notifications\AccountCreatedByAdmin;
use App\Notifications\PasswordResetByAdmin;
use App\Traits\LogsAuditEvents;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class StudentService
{
    use LogsAuditEvents;

    public function __construct(
        private readonly NotificationService $notifications,
        private readonly SiblingAccountService $siblings,
    ) {}

    /**
     * الأدمن يضع البريد/كلمة المرور مباشرة — الحساب نشط فوراً بلا education_type
     * (NULL = الملف الشخصي غير مكتمل، الطالب يُكمله بنفسه عند أول دخول). بلا
     * دعوة ولا رابط منتهي الصلاحية إطلاقاً — الطالب يدخل بكلمة المرور متى شاء.
     */
    public function createByAdmin(array $data, User $admin, ?int $notificationDelaySeconds = null): Student
    {
        // الدخول بالهاتف (CreatesAccountByPhone): الرقم وحده بلا بريد ولا كلمة مرور. app() لا حقن:
        // PhoneOtpService تعتمد على AuthService
        $loginPhone = app(PhoneOtpService::class)->adminCreatedLoginPhone($data['phone'] ?? null);

        return DB::transaction(function () use ($data, $admin, $notificationDelaySeconds, $loginPhone) {
            $user = User::create([
                'name' => $data['name'],
                'email' => $data['email'] ?? null,
                'phone' => $loginPhone ?? $data['phone'] ?? null,
                'role' => 'student',
                'password' => $data['password'] ?? null,
                'is_active' => true,
                'timezone' => $data['timezone'] ?? 'Asia/Riyadh',
            ]);

            $student = Student::create([
                'user_id' => $user->id,
                'country_id' => $data['country_id'] ?? null,
                'region_id' => $data['region_id'] ?? null,
                'created_by' => $admin->id,
            ]);

            $this->notifications->send(
                $user,
                new AccountCreatedByAdmin('student', $loginPhone === null ? $data['password'] : null),
                'student.account_created',
                $notificationDelaySeconds,
            );

            $this->audit('student.account_created', $student, [], ['email' => $user->email, 'phone' => $user->phone]);

            return $student;
        });
    }

    /** يملأ الطالب بياناته الأكاديمية بنفسه بعد أول دخول — نفس حقول التسجيل الذاتي (RegisterStudentRequest) */
    public function completeProfile(Student $student, array $data): Student
    {
        // البريد على حساب المستخدم لا الطالب — يصل فقط لمن سجّل برقمه بلا بريد (UpdateStudentProfileRequest)
        $email = Arr::pull($data, 'email');

        DB::transaction(function () use ($student, $data, $email) {
            $student->fill($data);
            $student->save();

            if (filled($email)) {
                $student->user->forceFill(['email' => $email])->save();
            }
        });

        return $student->fresh();
    }

    /**
     * الأدمن يضع كلمة مرور جديدة مباشرة (بلا حاجة لمعرفة القديمة) — يوازي
     * AuthService::updatePassword من ناحية إبطال الجلسات القائمة (دفاع في
     * العمق: كلمة مرور جديدة تُبطل كل دخول سابق فوراً)، ويُرسِلها للطالب
     * بالبريد (PasswordResetByAdmin) تماماً كما تُرسَل عند إنشاء الحساب.
     */
    /** الأدمن يعدّل اسم/بريد/هاتف الطالب — يُسجَّل الفرق فقط في سجل التدقيق */
    public function updateAccountByAdmin(Student $student, array $data, User $admin): Student
    {
        $student->loadMissing('user');
        $user = $student->user;

        $user->fill($data);
        $changed = $user->getDirty();

        if ($changed) {
            $old = array_intersect_key($user->getOriginal(), $changed);
            $user->save();
            $this->audit('student.account_updated_by_admin', $student, $old, $changed, null, $admin->id);
        }

        return $student;
    }

    public function resetPasswordByAdmin(Student $student, string $newPassword, User $admin): void
    {
        $student->loadMissing('user');
        $user = $student->user;

        // الدخول ببريد العائلة يميّز الحساب بكلمة المرور — لا تكرار داخل العائلة.
        // لحساب أخ يصل الإشعار لبريد الأساسي (contactEmail)
        $this->siblings->ensurePasswordFreeInFamily($user, $newPassword);

        $user->update(['password' => $newPassword]);
        $user->tokens()->delete();

        $this->notifications->send($user, new PasswordResetByAdmin($newPassword), 'student.password_reset_by_admin');

        $this->audit('student.password_reset_by_admin', $student, [], [], null, $admin->id);
    }
}
