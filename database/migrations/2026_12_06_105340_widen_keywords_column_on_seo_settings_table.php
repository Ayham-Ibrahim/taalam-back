<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// VARCHAR(500) ضيّقة جداً لقوائم كلمات مفتاحية كبيرة (مئات الكلمات) — TEXT
// بدل doctrine/dbal change() (غير مثبَّت بالمشروع، راجع نفس النمط بباقي الـmigrations).
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE seo_settings MODIFY keywords TEXT NULL');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE seo_settings MODIFY keywords VARCHAR(500) NULL');
    }
};
