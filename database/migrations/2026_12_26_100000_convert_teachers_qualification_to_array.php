<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * المعلم صار يقدر يختار أكثر من مؤهل علمي معاً (مثلاً بكالوريوس + ماجستير)، فالعمود
 * الفردي (enum) تحوّل لمصفوفة JSON. القيم القديمة (قيمة واحدة لكل معلم) تُحفَظ
 * كعنصر وحيد بالمصفوفة الجديدة — لا فقدان بيانات.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('teachers', function (Blueprint $table) {
            $table->json('qualifications')->nullable()->after('qualification');
        });

        DB::table('teachers')->whereNotNull('qualification')->orderBy('id')->chunkById(500, function ($rows) {
            foreach ($rows as $row) {
                DB::table('teachers')->where('id', $row->id)->update([
                    'qualifications' => json_encode([$row->qualification]),
                ]);
            }
        });

        Schema::table('teachers', function (Blueprint $table) {
            $table->dropColumn('qualification');
        });
    }

    public function down(): void
    {
        Schema::table('teachers', function (Blueprint $table) {
            $table->enum('qualification', [
                'bachelor', 'master', 'phd', 'professional_cert', 'diploma',
            ])->nullable()->after('qualifications');
        });

        DB::table('teachers')->whereNotNull('qualifications')->orderBy('id')->chunkById(500, function ($rows) {
            foreach ($rows as $row) {
                $first = json_decode((string) $row->qualifications, true)[0] ?? null;
                if ($first !== null) {
                    DB::table('teachers')->where('id', $row->id)->update(['qualification' => $first]);
                }
            }
        });

        Schema::table('teachers', function (Blueprint $table) {
            $table->dropColumn('qualifications');
        });
    }
};
