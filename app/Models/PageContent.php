<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** نصوص صفحة ثابتة مُخصَّصة من الأدمن — خريطة مفاتيح مسطّحة (راجع migration الجدول) */
class PageContent extends Model
{
    protected $fillable = ['page_key', 'content'];

    protected $casts = [
        'content' => 'array',
    ];
}
