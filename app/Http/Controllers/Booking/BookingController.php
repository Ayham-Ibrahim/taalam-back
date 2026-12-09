<?php

namespace App\Http\Controllers\Booking;

use App\Exports\BookingsExport;
use App\Exports\FinanceBookingsExport;
use App\Http\Controllers\Controller;
use App\Http\Requests\Booking\CreateManualBookingRequest;
use App\Http\Requests\Booking\DeleteBookingRequest;
use App\Http\Requests\Booking\RejectBookingRequest;
use App\Http\Requests\Booking\RequestBookingExtensionRequest;
use App\Http\Requests\Booking\RequestIndividualBookingRequest;
use App\Models\Booking;
use App\Models\Package;
use App\Models\Student;
use App\Services\BookingService;
use App\Services\InvoicePdfService;
use App\Services\PaymentService;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Facades\Excel;
use RuntimeException;

class BookingController extends Controller
{
    /** فلتر تاريخ إنشاء الحجز في القائمة والتصدير (Booking::scopeCreatedBetween) */
    private const DATE_FILTER_RULES = [
        'date_from' => ['nullable', 'date_format:Y-m-d'],
        'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
    ];

    public function __construct(
        private readonly BookingService $bookingService,
        private readonly PaymentService $paymentService,
        private readonly InvoicePdfService $invoicePdfService,
    ) {}

    public function index(Request $request)
    {
        $this->authorize('viewAny', Booking::class);
        $this->bookingService->expireStalePendingTeacherConfirmations();
        $this->bookingService->expireStalePendingPayments();

        $request->validate(self::DATE_FILTER_RULES);

        $user = $request->user();

        $bookings = Booking::query()
            ->with([
                'package:id,title,session_format,subject_id,audience,is_trial',
                'package.subject:id,name_ar',
                'package.curricula:id,name_ar',
                'package.schedules:id,package_id,start_time,end_time',
                'teacher:id,user_id',
                'teacher.user:id,name,avatar_path',
                'student:id,user_id',
                'student.user:id,name,avatar_path',
                'parent:id,reference',
            ])
            ->visibleTo($user)
            ->when($request->filled('student_id'), fn ($q) => $q->where('student_id', $request->integer('student_id')))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')))
            ->createdBetween($request->input('date_from'), $request->input('date_to'))
            ->latest()
            ->paginate($request->integer('per_page', 20));

        // الطلبات المعلَّقة: المواعيد المطلوبة كلحظات UTC — يعرضها كل طرف بتوقيته (لا بتوقيت الطالب الخام)
        $bookings->getCollection()
            ->where('status', 'pending_teacher_confirmation')
            ->each->append('requested_starts_at');

        return $this->paginate($bookings);
    }

    /** Excel لصفحة الحجوزات والمدفوعات (الأدمن/المحاسب) بنفس فلتر الحالة والتاريخ — ورقة للحصص وورقة للدعم الأكاديمي */
    public function export(Request $request)
    {
        $this->authorize('export', Booking::class);

        $request->validate([
            'status' => ['nullable', 'in:'.implode(',', [...array_keys(BookingsExport::STATUS_LABELS), ...array_keys(BookingsExport::STATUS_GROUPS)])],
            ...self::DATE_FILTER_RULES,
        ]);

        return Excel::download(new FinanceBookingsExport($request->only(['status', 'date_from', 'date_to'])), 'bookings.xlsx');
    }

    public function show(Request $request, Booking $booking)
    {
        $this->authorize('view', $booking);
        $this->bookingService->expireStalePendingTeacherConfirmations();
        $this->bookingService->expireStalePendingPayments();
        $booking->refresh();

        $booking->append('requested_starts_at');

        // آخر موعد لطلب تمديد الاشتراك (null = بلا مهلة بعد) — الفحص الملزم في requestExtension
        $booking->setAttribute('extendable_until', $booking->isExtension()
            ? null
            : $this->bookingService->extensionDeadline($booking)?->toIso8601String());

        $booking->load([
            'attendedSessions',
            'attendedSessions.teacher.user:id,name,avatar_path',
            'attendedSessions.rescheduleRequests' => fn ($q) => $q->select('id', 'class_session_id', 'requested_by', 'status', 'created_at')
                ->where('status', 'pending')
                ->latest(),
            'payments',
            // subject_id: بدونه لا تُحمَّل علاقة package.subject فتظهر المادة فارغة
            'package:id,title,description,subject_id,session_format,sessions_count,audience,is_trial',
            'package.subject:id,name_ar',
            'package.curricula:id,name_ar',
            // day_of_week: أيام الباقة الفردية لاختيار مواعيد التمديد
            'package.schedules:id,package_id,day_of_week,start_time,end_time',
            // timezone وساعات التوفّر: لتعطيل أوقات التمديد خارج ساعات عمل المعلم (بمنطقته هو)
            'teacher.user:id,name,avatar_path,timezone',
            'teacher.availabilityTimes:id,teacher_id,day_of_week,start_time,end_time',
            'parent:id,reference,sessions_total',
            'extensions:id,parent_booking_id,reference,status,sessions_total,sessions_used,sessions_remaining,amount_paid,currency,hold_expires_at,confirmed_at,created_at,requested_slots,requested_date,requested_start_time,requested_timezone,cancellation_reason',
            // جلسات التمديدات تُعرض مع جلسات الاشتراك الأصلي في صفحته
            'extensions.attendedSessions',
            'extensions.attendedSessions.teacher.user:id,name,avatar_path',
            'extensions.attendedSessions.rescheduleRequests' => fn ($q) => $q->select('id', 'class_session_id', 'requested_by', 'status', 'created_at')
                ->where('status', 'pending')
                ->latest(),
        ]);

        // المواعيد المطلوبة لكل تمديد كلحظات UTC — تُعرض بتوقيت حساب المشاهد
        $booking->extensions->each->append('requested_starts_at');

        return $this->success($booking);
    }

    /** الطالب يحجز باقة فردية فوراً — موعد مستقل لكل جلسة من الأوقات المتاحة، ثم الدفع. */
    public function bookIndividual(RequestIndividualBookingRequest $request, Package $package)
    {
        $student = $request->user()->loadMissing('student')->student;

        $booking = $this->bookingService->requestIndividualBooking(
            $student,
            $package,
            $request->validated('slots'),
            $request->validated('coupon_code'),
            $request->validated('timezone'),
        );

        // الحجز فوري بلا موافقة المعلم — المواعيد محجوزة طوال مهلة الدفع (checkout)، والمجانية مؤكَّدة
        $message = $booking->status === 'confirmed'
            ? 'تم تأكيد الحجز — يمكنك التواصل مع المعلم عبر المحادثات'
            : 'تم حجز المواعيد مؤقتاً، أكمل الدفع لتأكيد الحجز — يمكنك التواصل مع المعلم عبر المحادثات قبل الدفع أو بعده';

        return $this->success($booking, $message, 201);
    }

    /**
     * الطالب يمدّد اشتراكه الفردي بنفس سعر الجلسة الذي دفعه — فوري بلا موافقة المعلم:
     * المواعيد تُحجز ويرجع التمديد pending_payment، ثم checkout كأي حجز فردي.
     */
    public function extend(RequestBookingExtensionRequest $request, Booking $booking)
    {
        $extension = $this->bookingService->requestExtension(
            $booking,
            $request->user()->loadMissing('student')->student,
            $request->validated('slots'),
        );

        return $this->success($extension, 'تم حجز مواعيد التمديد، أكمل الدفع لتأكيدها', 201);
    }

    /**
     * المعلم يمدّد اشتراك طالبه بمواعيد يحددها — الجلسات تُنشأ فوراً، والطالب يُبلَّغ بطلب الدفع
     * ويدفع من صفحة اشتراكه خلال مهلة الحجز.
     */
    public function extendForStudent(RequestBookingExtensionRequest $request, Booking $booking)
    {
        $extension = $this->bookingService->createExtensionByTeacher(
            $booking,
            $request->user(),
            $request->validated('slots'),
        );

        return $this->success($extension, 'تم تمديد الاشتراك وإرسال طلب الدفع للطالب', 201);
    }

    /** المعلم يوافق على طلب حجز فردي — تُنشأ الجلسات ويُنشأ الدفع المعلَّق. */
    public function approveRequest(Request $request, Booking $booking)
    {
        $this->authorize('respondToRequest', $booking);
        $this->bookingService->expireStalePendingTeacherConfirmations();
        $booking->refresh();

        $booking = $this->bookingService->approveIndividualRequest($booking, $request->user());

        return $this->success($booking, 'تمت الموافقة على طلب الحجز');
    }

    /** المعلم يرفض طلب حجز فردي — لا شيء للاسترداد لأنه لم يُدفع بعد. */
    public function rejectRequest(RejectBookingRequest $request, Booking $booking)
    {
        $this->bookingService->expireStalePendingTeacherConfirmations();
        $booking->refresh();

        $booking = $this->bookingService->rejectIndividualRequest(
            $booking,
            $request->user(),
            $request->validated('reason'),
        );

        return $this->success($booking, 'تم رفض طلب الحجز');
    }

    /** الطالب يكمل الدفع بعد موافقة المعلم على طلبه. */
    public function checkout(Request $request, Booking $booking)
    {
        $this->authorize('view', $booking);

        if ($booking->status !== 'pending_payment') {
            return $this->error('هذا الحجز ليس بانتظار الدفع', 422);
        }

        $checkoutUrl = $this->paymentService->createCheckoutSessionForBooking($booking);

        return $this->success(['checkout_url' => $checkoutUrl]);
    }

    /** الطالب يطبّق كود خصم على حجزه المعلَّق قبل إكمال الدفع */
    public function applyCoupon(Request $request, Booking $booking)
    {
        abort_unless($request->user()->loadMissing('student')->student?->id === $booking->student_id, 403);

        $data = $request->validate(['coupon_code' => ['required', 'string', 'max:30']]);

        $booking = $this->bookingService->applyCoupon(
            $booking,
            $data['coupon_code'],
            fn ($payment) => $this->paymentService->discardOpenCheckoutSession($payment),
        );

        return $this->success($booking, 'تم تطبيق كود الخصم');
    }

    public function joinGroup(Request $request, Package $package)
    {
        $this->authorize('create', Booking::class);

        $couponCode = $request->validate(['coupon_code' => ['nullable', 'string', 'max:30']])['coupon_code'] ?? null;

        $student = $request->user()->loadMissing('student')->student;

        $booking = $this->bookingService->joinGroupPackage($student, $package, $couponCode);
        $checkoutUrl = $this->paymentService->createCheckoutSessionForBooking($booking);

        return $this->success([
            'booking' => $booking,
            'checkout_url' => $checkoutUrl,
        ], 'تم إنشاء الحجز، أكمل الدفع لتأكيده', 201);
    }

    /** تنزيل فاتورة الحجز كملف PDF — لا فاتورة قبل إتمام الدفع. */
    public function downloadInvoice(Request $request, Booking $booking)
    {
        $this->authorize('view', $booking);

        try {
            $pdf = $this->invoicePdfService->forBooking($booking);
        } catch (RuntimeException $e) {
            return $this->error($e->getMessage(), 422);
        }

        return $this->pdfDownload($pdf, "invoice-{$booking->reference}.pdf");
    }

    public function createManual(CreateManualBookingRequest $request, Package $package)
    {
        $student = Student::findOrFail($request->validated('student_id'));

        $booking = $this->bookingService->createManualBooking(
            $student,
            $package,
            $request->user(),
            $request->validated('reason'),
            $request->validated('slots'),
            $request->validated('coupon_code'),
        );

        return $this->success($booking, 'تم إنشاء الحجز اليدوي بنجاح', 201);
    }

    /** حذف إداري لحجز لم يُدفع ثمنه بعد فقط — BookingService::delete يرفض أي حجز مدفوع. */
    public function destroy(DeleteBookingRequest $request, Booking $booking)
    {
        $this->bookingService->delete($booking, $request->user(), $request->validated('reason'));

        return $this->success(null, 'تم حذف الحجز بنجاح');
    }
}
