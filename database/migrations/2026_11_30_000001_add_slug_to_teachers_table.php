<?php

use App\Models\Teacher;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * رابط ملف المعلم العام كان /teacher/{id} — يكشف عدد المعلمين ويسمح بتعداد الملفات
 * بالتسلسل. الـ slug (من الاسم، مع -2/-3 عند التكرار) يحلّ محلّه في الروابط العامة، والرقم يبقى
 * مقبولاً في الـ API كي لا تنكسر الروابط المنشورة سابقاً (الفرونت يحوّلها للـ slug).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('teachers', function (Blueprint $table) {
            $table->string('slug', 64)->nullable()->unique()->after('user_id');
        });

        DB::table('teachers')
            ->leftJoin('users', 'users.id', '=', 'teachers.user_id')
            ->whereNull('teachers.slug')
            ->orderBy('teachers.id')
            ->get(['teachers.id', 'teachers.display_name_en', 'users.name'])
            ->each(fn ($row) => DB::table('teachers')
                ->where('id', $row->id)
                ->update(['slug' => Teacher::generateSlug($row->display_name_en ?: $row->name)]));
    }

    public function down(): void
    {
        Schema::table('teachers', function (Blueprint $table) {
            $table->dropUnique(['slug']);
            $table->dropColumn('slug');
        });
    }
};
