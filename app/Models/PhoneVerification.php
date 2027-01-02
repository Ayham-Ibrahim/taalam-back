<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;

class PhoneVerification extends Model
{
    use Prunable;

    public const MAX_ATTEMPTS = 5;

    public const PURPOSE_LOGIN = 'login';

    public const PURPOSE_CHANGE_PHONE = 'change_phone';

    public const PURPOSE_REGISTER = 'register';

    /** ربط رقم بحساب قديم بلا رقم بعد إثبات بريده وكلمة مروره — PhoneOtpService::linkPhone */
    public const PURPOSE_LINK = 'link_phone';

    /** شراء باقة دعم بلا حساب (رابط مشاركة) — PhoneOtpService::sendGuestPurchaseCode/verifyGuestPurchaseCode */
    public const PURPOSE_GUEST_PURCHASE = 'guest_purchase';

    protected $fillable = [
        'phone',
        'purpose',
        'user_id',
        'code_hash',
        'expires_at',
        'attempts',
        'used_at',
        'ip_address',
    ];

    protected $hidden = [
        'code_hash',
    ];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'used_at' => 'datetime',
        ];
    }

    /** حدود الإرسال تنظر لآخر ساعة فقط — ما هو أقدم من يوم لا حاجة له (model:prune في routes/console.php) */
    public function prunable(): Builder
    {
        return static::where('created_at', '<', now()->subDay());
    }

    public function isUsable(): bool
    {
        return $this->used_at === null
            && $this->expires_at->isFuture()
            && $this->attempts < self::MAX_ATTEMPTS;
    }
}
