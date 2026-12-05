<?php

namespace App\Http\Controllers;

use App\Http\Requests\Admin\StoreHeroImageRequest;
use App\Models\HeroImage;
use App\Services\FileStorage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * إدارة صور الهيرو العائمة بالصفحة الرئيسية — تجربة محلية (دوّار صور الهيرو
 * الذي استبدل صورة hero-teacher.webp الثابتة). القائمة فاضية افتراضياً، فتعرض
 * الواجهة الصورة الأصلية الافتراضية حتى يرفع الأدمن صوراً من هذه الشاشة.
 */
class HeroImageController extends Controller
{
    public function index()
    {
        return $this->success(
            HeroImage::query()->orderBy('sort_order')->get(['id', 'path', 'sort_order', 'gradient'])
        );
    }

    public function store(StoreHeroImageRequest $request)
    {
        $file = $request->file('image');

        // يُحسَب من الملف المرفوع مباشرة، قبل التخزين — راجع توثيق extractGradientColors
        $gradient = FileStorage::extractGradientColors($file->getRealPath());

        // 1600px بدل الحد الافتراضي 640px (مصمَّم لأفاتار/غاليري) — صورة الهيرو
        // تُعرض بعرض يصل لـ 500px على شاشات retina عادية، فـ640px كانت ستُخرِج
        // صورة ضبابية واضحة.
        $path = FileStorage::storeFile($file, 'hero_images', 'img', 'public', 1600);

        $nextOrder = (int) (HeroImage::query()->max('sort_order') ?? 0) + 1;

        $heroImage = HeroImage::create([
            'path' => $path,
            'sort_order' => $nextOrder,
            'gradient' => $gradient,
        ]);

        return $this->success($heroImage, 'تم رفع الصورة بنجاح', 201);
    }

    public function destroy(Request $request, HeroImage $heroImage)
    {
        if (! $request->user()->isAdmin()) {
            abort(403);
        }

        // path مخزَّن كرابط عام كامل (نفس عائد FileStorage::storeFile) — لازم يُحوَّل
        // لمسار نسبي قبل الحذف (نفس نمط AuthService::deleteAvatar، لا FileStorage::deleteFile
        // التي تتوقع public_path خام فتفشل بصمت مع رابط كامل كهذا)
        Storage::disk('public')->delete(Str::after($heroImage->path, '/storage/'));
        $heroImage->delete();

        return $this->success(null, 'تم حذف الصورة بنجاح');
    }

    /** تبديل ترتيب صورتين متجاورتين — زرّا "أعلى/أسفل" بالواجهة بدل سحب وإفلات كامل */
    public function reorder(Request $request, HeroImage $heroImage)
    {
        if (! $request->user()->isAdmin()) {
            abort(403);
        }

        $request->validate(['direction' => ['required', 'in:up,down']]);

        $neighbor = $request->input('direction') === 'up'
            ? HeroImage::query()->where('sort_order', '<', $heroImage->sort_order)->orderByDesc('sort_order')->first()
            : HeroImage::query()->where('sort_order', '>', $heroImage->sort_order)->orderBy('sort_order')->first();

        if ($neighbor) {
            [$a, $b] = [$heroImage->sort_order, $neighbor->sort_order];
            $heroImage->update(['sort_order' => $b]);
            $neighbor->update(['sort_order' => $a]);
        }

        return $this->success(
            HeroImage::query()->orderBy('sort_order')->get(['id', 'path', 'sort_order', 'gradient'])
        );
    }
}
