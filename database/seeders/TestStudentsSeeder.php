<?php

namespace Database\Seeders;

use App\Models\Curriculum;
use App\Models\Stage;
use App\Models\Student;
use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * 5 حسابات طلاب وهمية للاختبار المحلي فقط (مثلاً اختبار تدفّق كتابة تقييم
 * معلم). لا تُشغَّل في الإنتاج. كلمة مرور الجميع: password
 */
class TestStudentsSeeder extends Seeder
{
    private const NAMES = ['خالد مراد', 'سلمى وهبي', 'يوسف قاسم', 'مايا سليم', 'زيد حمادة'];

    public function run(): void
    {
        $curriculum = Curriculum::firstOrCreate(
            ['code' => 'national'],
            ['name_ar' => 'المنهج الوطني', 'name_en' => 'National', 'sort_order' => 1, 'is_active' => true],
        );
        $stage = Stage::firstOrCreate(
            ['code' => 'secondary'],
            ['name_ar' => 'المرحلة الثانوية', 'education_type' => 'school', 'sort_order' => 1, 'is_active' => true],
        );

        foreach (self::NAMES as $i => $name) {
            $user = User::updateOrCreate(
                ['email' => sprintf('demo.student%02d@taalam.test', $i + 1)],
                ['name' => $name, 'role' => 'student', 'email_verified_at' => now(), 'password' => bcrypt('password')],
            );

            Student::updateOrCreate(
                ['user_id' => $user->id],
                [
                    'education_type' => 'school',
                    'curriculum_id' => $curriculum->id,
                    'stage_id' => $stage->id,
                    'grade' => 11,
                    'birth_date' => now()->subYears(16),
                    'guardian_name' => $name,
                    'guardian_phone' => '0500000000',
                ],
            );
        }

        $this->command?->info('5 طلاب تجريبيين جاهزون (demo.student01..05@taalam.test، كلمة المرور: password)');
    }
}
