<?php

namespace App\Policies;

use App\Models\Package;
use App\Models\User;

class PackagePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isAdmin() || $user->loadMissing('teacher')->teacher !== null;
    }

    public function view(User $user, Package $package): bool
    {
        return $user->isAdmin() || $user->loadMissing('teacher')->teacher?->id === $package->teacher_id;
    }

    public function create(User $user): bool
    {
        $teacher = $user->loadMissing('teacher')->teacher;

        return $teacher !== null && $teacher->isVerified() && ! $teacher->isTrainingCenter();
    }

    public function update(User $user, Package $package): bool
    {
        return $user->loadMissing('teacher')->teacher?->id === $package->teacher_id;
    }

    /** اسم/وصف/سعر/عدد جلسات باقة معتمدة — للمعلم المالك وللأدمن، وباقة الحملة يديرها الأدمن فقط */
    public function updateApproved(User $user, Package $package): bool
    {
        if ($package->isCampaign()) {
            return $user->isAdmin();
        }

        return $user->isAdmin() || $user->loadMissing('teacher')->teacher?->id === $package->teacher_id;
    }

    /** أوقات الباقة الفردية بعد اعتمادها — للمعلم المالك فقط، وباقة الحملة أوقاتها للأدمن */
    public function updateSchedules(User $user, Package $package): bool
    {
        return ! $package->isCampaign() && $user->loadMissing('teacher')->teacher?->id === $package->teacher_id;
    }

    public function submit(User $user, Package $package): bool
    {
        return $user->loadMissing('teacher')->teacher?->id === $package->teacher_id;
    }

    /** باقة الحملة ينشئها الأدمن باسم المعلم — تعطيلها وتفعيلها للأدمن وحده */
    public function disable(User $user, Package $package): bool
    {
        return $user->isAdmin() || (! $package->isCampaign() && $user->loadMissing('teacher')->teacher?->id === $package->teacher_id);
    }

    public function enable(User $user, Package $package): bool
    {
        return $user->isAdmin() || (! $package->isCampaign() && $user->loadMissing('teacher')->teacher?->id === $package->teacher_id);
    }

    /** باقة الحملة يحذفها الأدمن وحده — نفس قاعدة التعطيل */
    public function delete(User $user, Package $package): bool
    {
        return $user->isAdmin() || (! $package->isCampaign() && $user->loadMissing('teacher')->teacher?->id === $package->teacher_id);
    }

    public function approve(User $user): bool
    {
        return $user->isAdmin();
    }

    public function reject(User $user): bool
    {
        return $user->isAdmin();
    }

    /** وسم بصري بحت على باقة معتمدة أصلاً — للأدمن وحده */
    public function feature(User $user): bool
    {
        return $user->isAdmin();
    }
}
