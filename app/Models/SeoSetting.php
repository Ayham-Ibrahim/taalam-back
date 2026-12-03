<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** نص السيو لكل صفحة ثابتة (عنوان/وصف/صورة مشاركة/فهرسة)، معدّل من الأدمن فقط */
class SeoSetting extends Model
{
    protected $fillable = ['page_key', 'title', 'description', 'keywords', 'og_image', 'noindex'];

    protected $casts = [
        'noindex' => 'boolean',
    ];
}
