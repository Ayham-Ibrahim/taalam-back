<?php

use App\Support\PhoneNormalizer;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * دخول الطالب برقم هاتفه ورمز واتساب:
 *
 * users.normalized_phone: الرقم بصيغة E.164 بلا + (PhoneNormalizer) — مفتاح مطابقة الدخول وقيد
 * التفرّد، فـ 0501234567 و+971501234567 رقم واحد. فهرس عادي لا unique عمداً: البيانات القائمة قد
 * تحمل الرقم نفسه بصيغتين في حسابين، وفرض unique هنا يُفشل الترحيل على الإنتاج. التفرّد يُفرض
 * للكتابات الجديدة بقاعدة UniquePhone، والرقم المكرر قديماً لا يدخل به أحد حتى تُحل ازدواجيته.
 *
 * phone_verifications: رموز OTP — مشفّرة، صالحة لدقائق، بعدد محاولات محدود، تُستهلك مرة واحدة.
 * purpose يفصل رمز الدخول عن رمز تغيير الرقم كي لا يُستعمل أحدهما مكان الآخر.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('normalized_phone', 20)->nullable()->after('phone')->index();
        });

        // تعبئة العمود الجديد فقط — لا يُمس أي عمود قائم
        DB::table('users')->whereNotNull('phone')->orderBy('id')->chunkById(500, function ($users) {
            foreach ($users as $user) {
                DB::table('users')->where('id', $user->id)->update([
                    'normalized_phone' => PhoneNormalizer::toInternational($user->phone),
                ]);
            }
        });

        Schema::create('phone_verifications', function (Blueprint $table) {
            $table->id();
            $table->string('phone', 20);
            $table->string('purpose', 20);
            $table->foreignId('user_id')->nullable()->constrained('users')->cascadeOnDelete();
            $table->string('code_hash');
            $table->timestamp('expires_at');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('used_at')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->timestamps();

            $table->index(['phone', 'purpose', 'created_at']);
            $table->index(['ip_address', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('phone_verifications');

        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['normalized_phone']);
            $table->dropColumn('normalized_phone');
        });
    }
};
