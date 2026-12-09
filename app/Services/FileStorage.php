<?php

namespace App\Services;

use Exception;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class FileStorage
{
    /**
     * Store photo and protect the site
     *
     * @param  mixed  $file  The uploaded file
     * @param  string  $folderName  The folder to upload the file to
     * @param  string  $suffix  The file type suffix (img, vid, aud, docs)
     * @return string|null The url of the stored file
     *
     * @throws HttpResponseException
     */
    public static function storeFile($file, string $folderName, $suffix, string $disk = 'public', int $maxImageDimension = 640)
    {
        try {
            $originalName = $file->getClientOriginalName();

            // // Check for double extensions in the file name
            // if (preg_match('/\.[^.]+\./', $originalName)) {
            //     self::throwValidationError('file', 'ان الملف الذي ارسلته غير امن');
            // }

            switch ($suffix) {
                case 'img':
                    $allowedMimeTypes = ['image/jpeg', 'image/png'];
                    $allowedExtensions = ['jpeg', 'png', 'jpg'];
                    break;

                case 'vid':
                    $allowedMimeTypes = ['video/mp4', 'video/webm', 'video/ogg', 'video/quicktime', 'video/x-ms-wmv'];
                    $allowedExtensions = ['mp4', 'webm', 'ogg', 'mov', 'wmv'];
                    break;

                case 'aud':
                    $allowedMimeTypes = ['audio/mpeg', 'audio/wav', 'audio/ogg', 'audio/aac'];
                    $allowedExtensions = ['mp3', 'wav', 'ogg', 'aac'];
                    break;

                // وثائق التوثيق (هوية/شهادات/خبرة...) — صورة أو PDF فقط عمداً؛ لا
                // Office ولا أي نوع آخر (RULE: يُرفَض HTML/فيديو/سكربت كوثيقة توثيق).
                case 'docs':
                    $allowedMimeTypes = ['application/pdf', 'image/jpeg', 'image/png'];
                    $allowedExtensions = ['pdf', 'jpeg', 'jpg', 'png'];
                    break;

                // غاليري نماذج أعمال الداعم الأكاديمي — صورة/PDF للمعاينة المباشرة
                // + PPT/Excel (حديث وقديم) للتنزيل فقط، لا معاينة مباشرة لهذين بالمتصفح.
                case 'gallery':
                    $allowedMimeTypes = [
                        'application/pdf', 'image/jpeg', 'image/png',
                        'application/vnd.openxmlformats-officedocument.presentationml.presentation',
                        'application/vnd.ms-powerpoint',
                        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                        'application/vnd.ms-excel',
                    ];
                    $allowedExtensions = ['pdf', 'jpeg', 'jpg', 'png', 'pptx', 'ppt', 'xlsx', 'xls'];
                    break;

                // مرفقات الجلسة (واجب/شرح/حل) بين المعلم والطالب — PDF وصور وWord فقط.
                case 'attachment':
                    $allowedMimeTypes = [
                        'application/pdf', 'image/jpeg', 'image/png',
                        'application/msword',
                        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                    ];
                    $allowedExtensions = ['pdf', 'jpeg', 'jpg', 'png', 'doc', 'docx'];
                    break;

                default:
                    self::throwValidationError('file', 'ان الملف الذي ارسلته غير امن');
            }

            $mime_type = $file->getMimeType();
            $extension = $file->getClientOriginalExtension();
            // Log::info("File validation details", [
            //     'file_name' => $file->getClientOriginalName(),
            //     'mime_type' => $mime_type,
            //     'extension' => $extension,
            //     'allowed_types' => $allowedMimeTypes,
            //     'allowed_extensions' => $allowedExtensions,
            //     'validation_result' => in_array($mime_type, $allowedMimeTypes) &&
            //         in_array($extension, $allowedExtensions)
            // ]);

            // if (! in_array($mime_type, $allowedMimeTypes) || ! in_array($extension, $allowedExtensions)) {
            if (! in_array($extension, $allowedExtensions)) {
                self::throwValidationError('file', 'نوع الملف غير مسموح به');
            }

            $fileName = Str::random(32);
            $fileName = preg_replace('/[^A-Za-z0-9_\-]/', '', $fileName);

            if ($suffix === 'img') {
                $compressed = self::compressImage($file->getRealPath(), $maxImageDimension);
            }

            // الامتداد الفعلي المخزَّن قد يختلف عن امتداد الرفع الأصلي (compressImage
            // يحوّل أي صورة فوتوغرافية بلا شفافية حقيقية لـJPEG دائماً، أصغر بعدة
            // أضعاف من PNG لنفس المحتوى — راجع توثيق compressImage)
            $storedExtension = isset($compressed) && $compressed !== null ? $compressed['extension'] : $extension;

            if (isset($compressed) && $compressed !== null) {
                // ضغط/تصغير حقيقي قبل التخزين (أفاتار/صور الهيرو/غاليري) — يقلّل حجم
                // الملف المرسَل للمتصفح لاحقاً (راجع PageSpeed "تحسين عرض الصور")؛
                // يطبَّق فقط على رفعات جديدة من الآن فصاعداً، الملفات القديمة المخزَّنة لا تُمس إطلاقاً.
                Storage::disk($disk)->put($folderName.'/'.$fileName.'.'.$storedExtension, $compressed['binary']);
                $path = $folderName.'/'.$fileName.'.'.$storedExtension;
            } else {
                $path = $file->storeAs($folderName, $fileName.'.'.$extension, $disk);
            }

            if ($disk !== 's3') {
                $expectedPath = Storage::disk($disk)->path($folderName.'/'.$fileName.'.'.$storedExtension);
                $actualPath = Storage::disk($disk)->path($path);

                if ($actualPath !== $expectedPath) {
                    Storage::disk($disk)->delete($path);
                    self::throwValidationError('file', 'حدث خطأ أثناء حفظ الملف');
                }
            }

            // القرص العام يعيد رابطاً عاماً دائماً — الأقراص الخاصة (local/s3) تعيد المسار الخام
            // فقط، ليُصار إلى الوصول له عبر Pre-signed URL محدود الصلاحية (RULE-06).
            // Storage::disk($disk) صراحةً لا Storage::url() المختصرة — تلك تحل القرص الافتراضي
            // (local، بلا إعداد url) وليس القرص الفعلي الذي خُزِّن عليه الملف.
            return $disk === 'public' ? Storage::disk($disk)->url($path) : $path;
        } catch (HttpResponseException $e) {
            // throwValidationError أعلاه (نوع/امتداد غير مسموح، اسم ملف غير آمن...)
            // يطرح هذا الاستثناء نفسه من داخل try — يجب أن يمر كما هو بلا تغيير،
            // وإلا فرسالة الرفض المحدَّدة تُستبدَل دوماً بالرسالة العامة أدناه فتضيع
            // على المستخدم معرفة السبب الفعلي للرفض.
            throw $e;
        } catch (Exception $e) {
            self::throwValidationError('file', 'حدث خطأ أثناء معالجة الملف');
        }
    }

    /**
     * يضغط/يصغّر صورة مرفوعة — دائماً، لا فقط حين تتجاوز أبعادها $maxDimension
     * (كانت نسخة سابقة تتجاهل الصور "الصغيرة أصلاً أبعاداً" فتُخزَّن خاماً بلا
     * أي ضغط، رغم احتمال وزنها الضخم فعلياً كملف PNG غير مضغوط جيداً). الافتراضي
     * 640px يغطي أفاتار/غاليري (أكبر حجم عرض فعلي بالواجهة دائرة 260px مضروبة
     * بشاشات Retina)، أما استدعاءات أكبر (متلاً صور الهيرو) فتُمرِّر حداً أعلى
     * يناسب عرضها الفعلي الأكبر بكثير.
     *
     * الامتداد المُعاد قد يختلف عن امتداد الرفع الأصلي: أي صورة بلا شفافية
     * حقيقية (الحالة الشائعة — صورة فوتوغرافية عادية ولو رُفعت كـPNG) تُحوَّل
     * JPEG دائماً، أصغر بعدة أضعاف من PNG لنفس المحتوى الفوتوغرافي تماماً؛
     * الشفافية الحقيقية (نادرة بهذه الحالات) وحدها تُبقي الصورة PNG.
     *
     * يعيد null إن تعذّر الضغط (GD غير مفعّل على السيرفر أو فشل فك الترميز)
     * فيُخزَّن الملف الأصلي كما هو دون أي تغيير في السلوك.
     */
    private static function compressImage(string $sourcePath, int $maxDimension = 640): ?array
    {
        if (! function_exists('imagecreatefromstring')) {
            return null;
        }

        $raw = file_get_contents($sourcePath);
        $image = @imagecreatefromstring($raw);

        if ($image === false) {
            return null;
        }

        $width = imagesx($image);
        $height = imagesy($image);

        if (max($width, $height) > $maxDimension) {
            $ratio = $maxDimension / max($width, $height);
            $newWidth = max(1, (int) round($width * $ratio));
            $newHeight = max(1, (int) round($height * $ratio));

            $resized = imagescale($image, $newWidth, $newHeight);
            imagedestroy($image);

            if ($resized === false) {
                return null;
            }

            $image = $resized;
        }

        $hasTransparency = self::hasRealTransparency($image);

        if ($hasTransparency) {
            imagealphablending($image, false);
            imagesavealpha($image, true);
            ob_start();
            imagepng($image, null, 6);
            $binary = ob_get_clean();
            imagedestroy($image);
            $extension = 'png';
        } else {
            // خلفية بيضاء خلف أي شفافية زخرفية غير مؤثّرة قبل الترميز JPEG (لا يدعم ألفا)
            $currentWidth = imagesx($image);
            $currentHeight = imagesy($image);
            $flat = imagecreatetruecolor($currentWidth, $currentHeight);
            imagefill($flat, 0, 0, imagecolorallocate($flat, 255, 255, 255));
            imagecopy($flat, $image, 0, 0, 0, 0, $currentWidth, $currentHeight);
            imagedestroy($image);

            ob_start();
            imagejpeg($flat, null, 82);
            $binary = ob_get_clean();
            imagedestroy($flat);
            $extension = 'jpg';
        }

        return $binary ? ['binary' => $binary, 'extension' => $extension] : null;
    }

    /**
     * يفحص عيّنة من بكسلات الصورة (لا كل بكسل، توفيراً للأداء) بحثاً عن أي ألفا
     * غير معدوم فعلياً — يكفي لتمييز صورة ذات شفافية حقيقية (شعار، أيقونة) عن
     * صورة فوتوغرافية عادية رُفعت صدفة بصيغة PNG بقناة ألفا فارغة بالكامل.
     */
    private static function hasRealTransparency($image): bool
    {
        $width = imagesx($image);
        $height = imagesy($image);
        $stepX = max(1, (int) ($width / 50));
        $stepY = max(1, (int) ($height / 50));

        for ($y = 0; $y < $height; $y += $stepY) {
            for ($x = 0; $x < $width; $x += $stepX) {
                $alpha = (imagecolorat($image, $x, $y) >> 24) & 0x7F;
                if ($alpha > 0) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * يستخرج 3 ألوان hex تمثّل الصورة (مهيمنة + مُغمَّقة قليلاً كي يبقى نص
     * أبيض فوقها مقروءاً) — تُستخدَم لتدرّج خلفية قسم الهيرو بالواجهة. يُحسَب
     * هنا وقت الرفع (خادم)، لا وقت العرض بمتصفح الزائر العام، تحديداً كي
     * نتجنّب قراءة بكسلات صورة عبر canvas من مصدر مختلف (يفشل بقيد CORS).
     * يعيد تدرّجاً أزرق افتراضياً إن تعذّر التحليل (GD غير مفعّل أو فشل فك الترميز).
     */
    public static function extractGradientColors(string $sourcePath): array
    {
        $fallback = ['#1A486B', '#194364', '#1A486B'];

        if (! function_exists('imagecreatefromstring')) {
            return $fallback;
        }

        $raw = file_get_contents($sourcePath);
        $image = @imagecreatefromstring($raw);

        if ($image === false) {
            return $fallback;
        }

        // تصغير لحجم صغير — يكفي لتقدير الألوان المهيمنة ويسرّع التكرار على كل بكسل
        $sampleSize = 48;
        $small = imagescale($image, $sampleSize, $sampleSize);
        imagedestroy($image);

        if ($small === false) {
            return $fallback;
        }

        $width = imagesx($small);
        $height = imagesy($small);

        // تجميع البكسلات بخانات خشنة (كل قناة لأقرب 32) لحساب تكرار كل لون تقريبي
        $buckets = [];
        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                $rgb = imagecolorat($small, $x, $y);
                $r = ($rgb >> 16) & 0xFF;
                $g = ($rgb >> 8) & 0xFF;
                $b = $rgb & 0xFF;
                $key = (intdiv($r, 32) * 32).','.(intdiv($g, 32) * 32).','.(intdiv($b, 32) * 32);
                $buckets[$key] = ($buckets[$key] ?? 0) + 1;
            }
        }
        imagedestroy($small);

        if (empty($buckets)) {
            return $fallback;
        }

        $totalPixels = $width * $height;
        $scored = [];
        foreach ($buckets as $key => $count) {
            [$r, $g, $b] = array_map('intval', explode(',', $key));
            [, $s, $v] = self::rgbToHsv($r, $g, $b);

            // ظلال شبه سوداء (v منخفضة جداً) تُحتسَب "مشبَّعة" رياضياً بـHSV رغم
            // أنها تبدو بلا لون فعلي للعين — نتجاهلها كمرشَّحة، وإلا تهيمن على
            // أي صورة فيها ظل بدل اللون الحقيقي المرئي بالصورة (راجع اختبار
            // صورة بخلفية بيضاء أعطى ألواناً سوداء عشوائية قبل هذا الفلتر).
            if ($v < 0.15) {
                continue;
            }

            $score = $s * 0.7 + ($count / $totalPixels) * 0.3;
            $scored[] = [$score, $r, $g, $b];
        }

        // لا مرشَّح ناجٍ (صورة بيضاء/رمادية بالكامل مثلاً) — التدرّج الافتراضي أنسب من ألوان عشوائية
        if (empty($scored)) {
            return $fallback;
        }

        usort($scored, fn ($a, $b) => $b[0] <=> $a[0]);

        $colors = [];
        foreach (array_slice($scored, 0, 3) as [, $r, $g, $b]) {
            $colors[] = self::darkenForBackground($r, $g, $b);
        }

        return $colors;
    }

    /** @return array{0: float, 1: float, 2: float} [hue 0-1, saturation 0-1, value 0-1] */
    private static function rgbToHsv(int $r, int $g, int $b): array
    {
        $r /= 255;
        $g /= 255;
        $b /= 255;
        $max = max($r, $g, $b);
        $min = min($r, $g, $b);
        $delta = $max - $min;

        $v = $max;
        $s = $max == 0 ? 0 : $delta / $max;

        if ($delta == 0) {
            $h = 0;
        } elseif ($max === $r) {
            $h = fmod((($g - $b) / $delta), 6) / 6;
        } elseif ($max === $g) {
            $h = ((($b - $r) / $delta) + 2) / 6;
        } else {
            $h = ((($r - $g) / $delta) + 4) / 6;
        }
        if ($h < 0) {
            $h += 1;
        }

        return [$h, $s, $v];
    }

    /** يغمّق لوناً مستخرَجاً (نفس منطق الإصدار الأول بـPython) كي يصلح خلفية فوقها نص أبيض */
    private static function darkenForBackground(int $r, int $g, int $b, float $targetV = 0.42): string
    {
        [$h, $s, $v] = self::rgbToHsv($r, $g, $b);
        $v = min($v, $targetV);
        $s = min(max($s, 0.35), 0.75);

        $i = (int) floor($h * 6);
        $f = $h * 6 - $i;
        $p = $v * (1 - $s);
        $q = $v * (1 - $f * $s);
        $t = $v * (1 - (1 - $f) * $s);

        [$r2, $g2, $b2] = match ($i % 6) {
            0 => [$v, $t, $p],
            1 => [$q, $v, $p],
            2 => [$p, $v, $t],
            3 => [$p, $q, $v],
            4 => [$t, $p, $v],
            default => [$v, $p, $q],
        };

        return sprintf('#%02X%02X%02X', (int) round($r2 * 255), (int) round($g2 * 255), (int) round($b2 * 255));
    }

    /**
     * Throw validation error in JSON format
     *
     * @param  string  $field
     * @param  string  $message
     *
     * @throws HttpResponseException
     */
    protected static function throwValidationError($field, $message)
    {
        $validator = Validator::make([], []);
        $validator->errors()->add($field, $message);

        throw new HttpResponseException(response()->json([
            'status' => 'error',
            'message' => 'حدث خطأ في التحقق من صحة البيانات',
            'errors' => $validator->errors(),
        ], 422));
    }

    /**
     * Check if a file exists and upload it.
     *
     * This method checks if a file exists in the request and uploads it to the specified folder.
     * If the file doesn't exist, it returns null.
     *
     * @param  Request  $request  The HTTP request object.
     * @param  string  $folder  The folder to upload the file to.
     * @param  string  $fileColumnName  The name of the file input field in the request.
     * @return string|null The file path if the file exists, otherwise null.
     */
    public static function fileExists($file, $old_file, string $folderName, $suffix)
    {
        if (! isset($file)) {
            return null;
        }
        self::deleteFile($old_file);

        return self::storeFile($file, $folderName, $suffix);
    }

    /**
     * Delete the specified file.
     *
     * This method takes a file path as input and deletes the corresponding file from the public directory.
     * It first checks if the file exists at the given file path, and if it does, it deletes the file using the `unlink()` function.
     *
     * @param  string  $file  The file path of the file to be deleted.
     * @return void
     */
    public static function deleteFile($file)
    {
        $filePath = public_path($file);
        if (file_exists($filePath)) {
            Storage::disk('public')->delete($filePath);
        }
    }

    /**
     * تنزيل إجباري (Content-Disposition: attachment) من قرص خاص (RULE-06) —
     * يُستدعى فقط خلف مسار محمي بتوقيع مؤقت.
     */
    public static function download(string $disk, string $path, string $downloadName)
    {
        return Storage::disk($disk)->download($path, $downloadName);
    }

    /**
     * عرض داخل المتصفح (Content-Disposition: inline) بدل تنزيل إجباري — لزر
     * "عرض الملف"، إذ يفتح PDF/صورة الوثيقة مباشرة في تبويب جديد بدل حفظه.
     */
    public static function view(string $disk, string $path, string $downloadName)
    {
        return Storage::disk($disk)->response($path, $downloadName);
    }
}
