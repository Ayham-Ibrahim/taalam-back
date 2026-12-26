<?php

namespace Database\Seeders;

use App\Models\Curriculum;
use App\Models\Language;
use App\Models\Stage;
use App\Models\Subject;
use App\Models\Teacher;
use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * 25 معلماً وهمياً للاختبار المحلي فقط — لتعبئة صفحات البحث/أنواع التعليم
 * (12 معلماً بالصفحة بعد التحويل من السحب اللانهائي لترقيم صفحات كلاسيكي)
 * بما يكفي لظهور أكثر من صفحة واحدة. لا تُشغَّل في الإنتاج. كلمة مرور الجميع: password
 */
class TestTeachersSeeder extends Seeder
{
    private const NAMES = [
        'أحمد سالم', 'سارة خليل', 'عمر فؤاد', 'ليلى حسن', 'كريم عادل',
        'نور الدين', 'هبة شريف', 'ياسر منصور', 'دينا عماد', 'طارق رامي',
        'ريهام نبيل', 'باسل وليد', 'ميرا سامي', 'فادي جورج', 'لينا خالد',
        'مازن أيمن', 'رنا فتحي', 'وائل حمدي', 'سلمى عارف', 'إياد نجيب',
        'جنى صلاح', 'رامي عدنان', 'ندى غسان', 'حسام زياد', 'آية مروان',
    ];

    private const CITIES = ['دبي', 'أبوظبي', 'الشارقة', 'عجمان', 'العين', 'الفجيرة'];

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
        $subject = Subject::firstOrCreate(
            ['code' => 'math'],
            ['name_ar' => 'رياضيات', 'name_en' => 'Math', 'education_type' => 'school', 'sort_order' => 1, 'is_active' => true],
        );
        $subject->stages()->syncWithoutDetaching([$stage->id]);
        $language = Language::firstOrCreate(['code' => 'ar'], ['name_ar' => 'العربية', 'is_active' => true]);

        $qualifications = ['bachelor', 'master', 'phd'];
        $experiences = ['1_3', '3_5', 'over_5'];

        foreach (self::NAMES as $i => $name) {
            $user = User::updateOrCreate(
                ['email' => sprintf('demo.teacher%02d@taalam.test', $i + 1)],
                ['name' => $name, 'role' => 'teacher', 'email_verified_at' => now(), 'password' => bcrypt('password')],
            );

            $teacher = Teacher::updateOrCreate(
                ['user_id' => $user->id],
                [
                    'teacher_type' => 'school',
                    'status' => 'verified',
                    'verified_at' => now(),
                    'bio' => "معلم {$name} متخصص في تدريس الرياضيات لجميع المراحل الدراسية، بأسلوب شرح مبسّط ومتابعة فردية لكل طالب.",
                    'qualifications' => [$qualifications[$i % count($qualifications)]],
                    'experience_years' => $experiences[$i % count($experiences)],
                    'city' => self::CITIES[$i % count(self::CITIES)],
                    'teaching_methods' => ['شرح مباشر', 'حل واجبات'],
                ],
            );

            // rating_avg/reviews_count غير قابلين للتعبئة الجماعية (محسوبان عادة من
            // تقييمات حقيقية) — نضبطهما مباشرة هنا فقط لتنويع نتائج البحث بصرياً
            $teacher->forceFill([
                'rating_avg' => round(3.5 + ($i % 6) * 0.3, 1),
                'reviews_count' => 5 + $i * 3,
            ])->save();

            $teacher->subjects()->syncWithoutDetaching([$subject->id]);
            $teacher->curricula()->syncWithoutDetaching([$curriculum->id]);
            $teacher->languages()->syncWithoutDetaching([$language->id]);
        }

        $this->command?->info('25 أستاذاً تجريبياً جاهزون (demo.teacher01..25@taalam.test، كلمة المرور: password)');
    }
}
