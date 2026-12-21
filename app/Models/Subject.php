<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class Subject extends Model
{
    protected $fillable = ['code', 'name_ar', 'name_en', 'education_type', 'sort_order', 'is_active'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function stages()
    {
        return $this->belongsToMany(Stage::class, 'subject_stage');
    }

    /**
     * code عمود مطلوب وفريد بالجدول، لكن استيرادات الإكسل (مواد جديدة أو
     * خانات تصنيف بأسماء مواد غير موجودة بعد) غالباً لا تحمل رمزاً — هاد
     * الرمز تعريفي بحت، لا معنى له، فقط لإرضاء القيد.
     */
    public static function generateUniqueCode(): string
    {
        do {
            $code = 'auto-'.Str::lower(Str::random(8));
        } while (self::where('code', $code)->exists());

        return $code;
    }
}
