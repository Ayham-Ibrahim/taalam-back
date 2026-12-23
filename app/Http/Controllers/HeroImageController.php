<?php

namespace App\Http\Controllers;

use App\Http\Requests\Admin\StoreHeroImageRequest;
use App\Http\Requests\Admin\UpdateHeroImageRequest;
use App\Models\HeroImage;
use App\Models\Package;
use App\Services\FileStorage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * إدارة صور/ويدجيتات الهيرو العائمة بالصفحة الرئيسية. كل صف إما نمط 'photo'
 * (صورة وتدرّج بس، السلوك الأصلي) أو نمط تفاعلي (مثلاً 'package_offer' —
 * بطاقة عرض باقة حقيقية). لازم تضل صورة واحدة على الأقل دائماً بالجدول —
 * destroy() يرفض حذف آخر صورة متبقية (الفرونت ما عاد عندها أي هيرو افتراضي
 * مدمج بالكود يظهر بديلاً لو فضيت القائمة بالكامل).
 */
class HeroImageController extends Controller
{
    private const SELECT_COLUMNS = ['id', 'path', 'background_path', 'type', 'config', 'sort_order', 'gradient'];

    public function index()
    {
        $items = HeroImage::query()->orderBy('sort_order')->get(self::SELECT_COLUMNS);

        return $this->success($items->map(fn (HeroImage $item) => $this->present($item)));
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
        $type = $request->string('type')->toString() ?: 'photo';

        $heroImage = HeroImage::create([
            'path' => $path,
            'background_path' => $this->storeBackgroundImage($request),
            'type' => $type,
            'config' => $this->buildConfig($request, $type),
            'sort_order' => $nextOrder,
            'gradient' => $gradient,
        ]);

        return $this->success($this->present($heroImage), 'تم الإضافة بنجاح', 201);
    }

    /**
     * تعديل عنصر موجود — الصورتان (الباقة والخلفية) اختياريتان، كل وحدة تبقى
     * كما هي إن لم يُرفَع ملف جديد لها تحديداً؛ النمط وبقية الإعدادات قابلة
     * للتغيير الكامل دائماً.
     */
    public function update(UpdateHeroImageRequest $request, HeroImage $heroImage)
    {
        // التخويل يحدث أصلاً داخل UpdateHeroImageRequest::authorize()
        $type = $request->string('type')->toString() ?: $heroImage->type;
        $updates = [
            'type' => $type,
            'config' => $this->buildConfig($request, $type),
        ];

        if ($file = $request->file('image')) {
            // الملف القديم يُحذَف فقط بعد نجاح تخزين الجديد — لا نترك العنصر بلا صورة لو فشل الرفع
            $oldPath = $heroImage->path;
            $updates['gradient'] = FileStorage::extractGradientColors($file->getRealPath());
            $updates['path'] = FileStorage::storeFile($file, 'hero_images', 'img', 'public', 1600);
            $heroImage->update($updates);
            Storage::disk('public')->delete(Str::after($oldPath, '/storage/'));
        } else {
            $heroImage->update($updates);
        }

        if ($bgFile = $request->file('background_image')) {
            $oldBackgroundPath = $heroImage->background_path;
            $heroImage->update(['background_path' => FileStorage::storeFile($bgFile, 'hero_images', 'img', 'public', 1600)]);
            if ($oldBackgroundPath) {
                Storage::disk('public')->delete(Str::after($oldBackgroundPath, '/storage/'));
            }
        }

        return $this->success($this->present($heroImage->fresh()), 'تم تحديث العنصر بنجاح');
    }

    private function storeBackgroundImage(Request $request): ?string
    {
        $bgFile = $request->file('background_image');

        return $bgFile ? FileStorage::storeFile($bgFile, 'hero_images', 'img', 'public', 1600) : null;
    }

    /**
     * يبني config حسب النمط — مشترك بين store()/update(). الشارة/العنوان/الوصف
     * المخصَّصة متاحة لكل الأنماط (لا حملة العدّ التنازلي فقط) — كل نمط مُضاف
     * من الداشبورد ممكن يستبدل نص الهيرو الافتراضي.
     */
    private function buildConfig(Request $request, string $type): array
    {
        $common = [
            'badge_text' => $request->string('badge_text')->toString() ?: null,
            'heading' => $request->string('heading')->toString() ?: null,
            'subtitle' => $request->string('subtitle')->toString() ?: null,
            // لون خلفية الوسم/الزر — متاحان لكل الأنماط، فاضي = اللون الافتراضي بالفرونت
            'tag_color' => $request->string('tag_color')->toString() ?: null,
            'button_color' => $request->string('button_color')->toString() ?: null,
        ];

        $specific = match ($type) {
            'photo' => ['ctas' => $this->buildCtas($request)],
            'package_offer' => [
                'package_id' => $request->integer('package_id'),
                // سعر قديم وهمي يُدخَل يدوياً لعرضه مشطوباً فوق سعر الباقة الحقيقي —
                // لا علاقة له بسعر الباقة الفعلي بقاعدة البيانات
                'old_price' => $request->filled('old_price') ? (float) $request->input('old_price') : null,
            ],
            'campaign_countdown' => [
                'discount_percent' => $request->integer('discount_percent'),
                'ends_at' => $request->string('ends_at')->toString(),
                'cta_link' => $request->string('cta_link')->toString() ?: null,
            ],
            'subject_picker' => ['count' => $request->integer('subject_count', 4)],
            default => [],
        };

        return array_merge($common, $specific);
    }

    /**
     * يبني مصفوفة أزرار CTA (حتى اثنين) لنمط "صورة عادية" — كل عنصر فيه نص أو
     * رابط يُحتفظ به؛ اللون اختياري، الفرونت يطبّق لوناً افتراضياً إن غاب.
     */
    private function buildCtas(Request $request): array
    {
        $ctas = [];

        foreach ((array) $request->input('ctas', []) as $cta) {
            $label = trim((string) ($cta['label'] ?? ''));
            $link = trim((string) ($cta['link'] ?? ''));

            if ($label === '' && $link === '') {
                continue;
            }

            $ctas[] = [
                'label' => $label ?: null,
                'link' => $link ?: null,
                'color' => $cta['color'] ?? null,
            ];
        }

        return array_slice($ctas, 0, 2);
    }

    /**
     * يحمّل بيانات الباقة الحقيقية الحالية (بدل تجميدها وقت الإنشاء) كي تبقى
     * البطاقة محدَّثة تلقائياً لو الأدمن/المعلم غيّر سعر الباقة أو عدد جلساتها لاحقاً.
     */
    private function present(HeroImage $item): array
    {
        $data = [
            'id' => $item->id,
            'path' => $item->path,
            'backgroundPath' => $item->background_path,
            'type' => $item->type,
            'sort_order' => $item->sort_order,
            'gradient' => $item->gradient,
            // نص مخصَّص اختياري — متاح لكل الأنماط، يستبدل شارة/عنوان/وصف الهيرو الافتراضي
            'badgeText' => $item->config['badge_text'] ?? null,
            'heading' => $item->config['heading'] ?? null,
            'subtitle' => $item->config['subtitle'] ?? null,
            'package' => null,
            'campaign' => null,
            'subjectCount' => null,
            // أزرار CTA المخصَّصة — نمط "صورة عادية" فقط، حتى اثنين؛ فاضية = الأزرار الافتراضية
            'ctas' => $item->config['ctas'] ?? [],
            // لون خلفية الوسم/الزر — متاحان لكل الأنماط، فاضي = اللون الافتراضي بالفرونت
            'tagColor' => $item->config['tag_color'] ?? null,
            'buttonColor' => $item->config['button_color'] ?? null,
            // سعر قديم وهمي (نمط "عرض خاص" فقط) — يُعرض مشطوباً فوق سعر الباقة الحقيقي
            'oldPrice' => $item->config['old_price'] ?? null,
        ];

        $packageId = $item->config['package_id'] ?? null;

        if ($item->type === 'package_offer' && $packageId) {
            $package = Package::query()->with(['teacher.user:id,name', 'subject:id,name_ar'])->find($packageId);

            if ($package) {
                $data['package'] = [
                    'id' => $package->id,
                    'title' => $package->title,
                    'subject' => $package->subject?->name_ar,
                    'sessionsCount' => $package->sessions_count,
                    // باقة حرة: price سعر الحد الأدنى (sessionsCount) والطالب يختار حتى maxSessions
                    'isFlexible' => $package->isFlexible(),
                    'maxSessions' => $package->isFlexible() ? $package->max_sessions : null,
                    'price' => (float) $package->student_price,
                    'currency' => $package->currency,
                    'discountPercent' => $package->discount_percent ? (float) $package->discount_percent : null,
                    'validityDays' => $package->validity_days,
                    'teacherName' => $package->teacher?->user?->name,
                    'teacherSlug' => $package->teacher?->slug,
                ];
            }
        }

        if ($item->type === 'campaign_countdown') {
            $data['campaign'] = [
                'discountPercent' => $item->config['discount_percent'] ?? null,
                'endsAt' => $item->config['ends_at'] ?? null,
                'ctaLink' => $item->config['cta_link'] ?? null,
            ];
        }

        if ($item->type === 'subject_picker') {
            $data['subjectCount'] = $item->config['count'] ?? 4;
        }

        return $data;
    }

    public function destroy(Request $request, HeroImage $heroImage)
    {
        if (! $request->user()->isAdmin()) {
            abort(403);
        }

        // لازم تضل صورة هيرو واحدة على الأقل دائماً — بدونها الواجهة بترجع
        // تعرض الصورة الافتراضية المدمجة بالكود (غير مرتبطة بالداشبورد إطلاقاً)
        if (HeroImage::query()->count() <= 1) {
            return $this->error('لا يمكن حذف آخر صورة هيرو — يجب أن تبقى صورة واحدة على الأقل', 422);
        }

        // path/background_path مخزّنان كرابط عام كامل (نفس عائد FileStorage::storeFile)
        // — لازم يُحوَّلا لمسار نسبي قبل الحذف (نفس نمط AuthService::deleteAvatar، لا
        // FileStorage::deleteFile التي تتوقع public_path خام فتفشل بصمت مع رابط كامل كهذا)
        Storage::disk('public')->delete(Str::after($heroImage->path, '/storage/'));
        if ($heroImage->background_path) {
            Storage::disk('public')->delete(Str::after($heroImage->background_path, '/storage/'));
        }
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

        $items = HeroImage::query()->orderBy('sort_order')->get(self::SELECT_COLUMNS);

        return $this->success($items->map(fn (HeroImage $item) => $this->present($item)));
    }
}
