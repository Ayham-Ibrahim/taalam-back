<?php

namespace App\Policies;

use App\Models\Booking;
use App\Models\User;

class BookingPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isFinance() || $user->isStudent() || $user->isTeacher();
    }

    public function view(User $user, Booking $booking): bool
    {
        return $user->isFinance()
            || $user->loadMissing('student')->student?->id === $booking->student_id
            || $user->loadMissing('teacher')->teacher?->id === $booking->teacher_id;
    }

    /** تصدير Excel لكل الحجوزات — الأدمن والمحاسب فقط */
    public function export(User $user): bool
    {
        return $user->isFinance();
    }

    public function create(User $user): bool
    {
        return $user->loadMissing('student')->student !== null;
    }

    /** طلب جلسات إضافية على الاشتراك — صاحبه الطالب فقط */
    public function extend(User $user, Booking $booking): bool
    {
        return $user->loadMissing('student')->student?->id === $booking->student_id;
    }

    /** تمديد اشتراك طالب بمواعيد يحددها المعلم مع طلب دفع للطالب — معلم الحجز أو الأدمن */
    public function extendForStudent(User $user, Booking $booking): bool
    {
        return $user->isAdmin() || $user->loadMissing('teacher')->teacher?->id === $booking->teacher_id;
    }

    public function createManual(User $user): bool
    {
        return $user->isAdmin();
    }

    /** الموافقة/الرفض على طلب حجز فردي — المعلم صاحب الباقة أو الأدمن فقط */
    public function respondToRequest(User $user, Booking $booking): bool
    {
        return $user->isAdmin() || $user->loadMissing('teacher')->teacher?->id === $booking->teacher_id;
    }

    /** حذف حجز غير مدفوع — إجراء إداري حصراً (BookingService::delete يرفض أي حجز مدفوع بصرف النظر عن هذا) */
    public function delete(User $user): bool
    {
        return $user->isAdmin();
    }
}
