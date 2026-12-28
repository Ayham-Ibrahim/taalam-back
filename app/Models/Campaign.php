<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * حملة إعلانية برابط خاص (/campaign/{slug}) يفتح باقاتها المخفضة (packages.campaign_id) مباشرة.
 * audience يحدد من يحجزها: new_accounts لمن سجّل من رابطها فقط، everyone لأي طالب.
 * max_uses_per_user عدد حجوزات الحساب من باقاتها (null = بلا حد).
 */
class Campaign extends Model
{
    public const AUDIENCE_NEW_ACCOUNTS = 'new_accounts';

    public const AUDIENCE_EVERYONE = 'everyone';

    protected $fillable = [
        'name',
        'slug',
        'audience',
        'max_uses_per_user',
        'is_active',
        'starts_at',
        'ends_at',
        'created_by',
    ];

    protected $attributes = [
        'audience' => self::AUDIENCE_NEW_ACCOUNTS,
        'max_uses_per_user' => 1,
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'max_uses_per_user' => 'integer',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
        ];
    }

    public function users()
    {
        return $this->hasMany(User::class);
    }

    public function packages()
    {
        return $this->hasMany(Package::class);
    }

    /** الحملة سارية (التسجيل والحجز): مفعّلة وضمن فترتها (إن حُددت) */
    public function isOpen(): bool
    {
        return $this->is_active
            && ($this->starts_at === null || $this->starts_at->isPast())
            && ($this->ends_at === null || $this->ends_at->isFuture());
    }

    public function isForEveryone(): bool
    {
        return $this->audience === self::AUDIENCE_EVERYONE;
    }

    /** يحق للحساب حجز باقاتها: العامة لأي حساب، والخاصة لمن سجّل من رابطها فقط */
    public function admits(?User $user): bool
    {
        return $user !== null && ($this->isForEveryone() || $user->campaign_id === $this->id);
    }
}
