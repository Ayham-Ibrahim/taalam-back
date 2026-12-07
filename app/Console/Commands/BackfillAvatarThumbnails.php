<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\FileStorage;
use Illuminate\Console\Command;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * يولّد نسخة مصغَّرة (160px) من الصورة الشخصية الحالية لكل مستخدم رفع صورة
 * فعلاً قبل إضافة ميزة avatar_thumb_path، بدل أن تبقى هذه الحسابات القديمة
 * بلا نسخة مصغَّرة إلى أن يعيدوا رفع صورهم بأنفسهم. لا يمسّ avatar_path
 * الأصلية أو الملف الأصلي إطلاقاً — يضيف فقط. آمن التكرار (يتجاهل من له
 * نسخة مصغَّرة أصلاً)، ولا يُشغَّل تلقائياً بأي مكان (استدعاء يدوي فقط).
 */
class BackfillAvatarThumbnails extends Command
{
    protected $signature = 'avatars:backfill-thumbnails {--dry-run : عرض عدد المستخدمين المتأثرين بلا تنفيذ فعلي}';

    protected $description = 'يولّد نسخة مصغَّرة (160px) من الصورة الشخصية لكل مستخدم له avatar_path بلا avatar_thumb_path بعد';

    public function handle(): int
    {
        $users = User::whereNotNull('avatar_path')->whereNull('avatar_thumb_path')->get();

        if ($users->isEmpty()) {
            $this->info('لا يوجد مستخدمون بحاجة لمعالجة — الكل إما بلا صورة أو له نسخة مصغَّرة أصلاً.');

            return self::SUCCESS;
        }

        $this->info("عدد المستخدمين المتأثرين: {$users->count()}");

        if ($this->option('dry-run')) {
            return self::SUCCESS;
        }

        $succeeded = 0;
        $failed = 0;

        $this->withProgressBar($users, function (User $user) use (&$succeeded, &$failed) {
            try {
                $relativePath = Str::after($user->avatar_path, '/storage/');
                $diskPath = Storage::disk('public')->path($relativePath);

                if (! file_exists($diskPath)) {
                    $failed++;

                    return;
                }

                $extension = pathinfo($diskPath, PATHINFO_EXTENSION) ?: 'jpg';
                $mimeType = $extension === 'png' ? 'image/png' : 'image/jpeg';
                $uploaded = new UploadedFile($diskPath, basename($diskPath), $mimeType, null, true);

                $thumbUrl = FileStorage::storeFile($uploaded, 'avatars', 'img', 'public', 160);
                $user->update(['avatar_thumb_path' => $thumbUrl]);
                $succeeded++;
            } catch (\Throwable $e) {
                $failed++;
            }
        });

        $this->newLine(2);
        $this->info("تم بنجاح: {$succeeded}، فشل: {$failed}");

        return self::SUCCESS;
    }
}
