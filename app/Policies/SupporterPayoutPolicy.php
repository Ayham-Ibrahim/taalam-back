<?php

namespace App\Policies;

use App\Models\User;

/** كشوف مستحقات الداعمين — مالية: الأدمن والمحاسب فقط (الداعم لا يراها حالياً) */
class SupporterPayoutPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isFinance();
    }

    public function view(User $user): bool
    {
        return $user->isFinance();
    }

    public function markPaid(User $user): bool
    {
        return $user->isFinance();
    }

    public function export(User $user): bool
    {
        return $user->isFinance();
    }
}
