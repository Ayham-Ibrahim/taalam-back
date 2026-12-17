<?php

namespace App\Http\Controllers;

use App\Models\FeaturedReview;
use App\Models\Review;
use Illuminate\Http\Request;

/**
 * تقييمات مميزة يختارها الأدمن يدوياً لقسم "ماذا يقول طلابنا" بالصفحة
 * الرئيسية — بديل التقييمات الوهمية الثابتة سابقاً. كل عنصر مجرد إشارة
 * لتقييم حقيقي (review_id)؛ بيانات المعلم/الطالب تُحمَّل حية عند كل قراءة
 * (present()) بدل تجميدها وقت الإضافة، فتبقى محدَّثة تلقائياً لو تغيّر اسم
 * المعلم أو انتقل الطالب لصف آخر لاحقاً. قائمة فاضية = لا يظهر القسم إطلاقاً
 * بالصفحة العامة (لا بيانات بديلة ثابتة).
 */
class FeaturedReviewController extends Controller
{
    private function withRelations()
    {
        return FeaturedReview::query()->with([
            'review.teacher.user:id,name',
            'review.student.user:id,name',
            'review.student.curriculum',
        ]);
    }

    public function index()
    {
        $items = $this->withRelations()->orderBy('sort_order')->get();

        return $this->success($items->map(fn (FeaturedReview $item) => $this->present($item))->filter()->values());
    }

    public function store(Request $request)
    {
        if (! $request->user()->isAdmin()) {
            abort(403);
        }

        $validated = $request->validate([
            'review_id' => ['required', 'integer', 'exists:reviews,id', 'unique:featured_reviews,review_id'],
        ], [
            'review_id.exists' => 'التقييم المختار غير موجود.',
            'review_id.unique' => 'هذا التقييم مضاف مسبقاً للقسم المميز.',
        ]);

        // لازم تعليق فعلي — قسم "ماذا يقول طلابنا" بطاقة بلا نص اقتباس كسر
        // بصرياً، فلا داعي نسمح أصلاً بإضافة تقييم بلا تعليق
        $review = Review::findOrFail($validated['review_id']);
        if (! trim((string) $review->comment)) {
            return $this->error('هذا التقييم بلا تعليق مكتوب — لا يمكن إضافته للقسم المميز.', 422);
        }

        $nextOrder = (int) (FeaturedReview::query()->max('sort_order') ?? 0) + 1;
        $item = FeaturedReview::create(['review_id' => $validated['review_id'], 'sort_order' => $nextOrder]);

        $item->load(['review.teacher.user:id,name', 'review.student.user:id,name', 'review.student.curriculum']);

        return $this->success($this->present($item), 'تمت الإضافة بنجاح', 201);
    }

    public function destroy(Request $request, FeaturedReview $featuredReview)
    {
        if (! $request->user()->isAdmin()) {
            abort(403);
        }

        $featuredReview->delete();

        return $this->success(null, 'تم الحذف بنجاح');
    }

    /** تبديل ترتيب عنصرين متجاورين — نفس نمط HeroImageController::reorder */
    public function reorder(Request $request, FeaturedReview $featuredReview)
    {
        if (! $request->user()->isAdmin()) {
            abort(403);
        }

        $request->validate(['direction' => ['required', 'in:up,down']]);

        $neighbor = $request->input('direction') === 'up'
            ? FeaturedReview::query()->where('sort_order', '<', $featuredReview->sort_order)->orderByDesc('sort_order')->first()
            : FeaturedReview::query()->where('sort_order', '>', $featuredReview->sort_order)->orderBy('sort_order')->first();

        if ($neighbor) {
            [$a, $b] = [$featuredReview->sort_order, $neighbor->sort_order];
            $featuredReview->update(['sort_order' => $b]);
            $neighbor->update(['sort_order' => $a]);
        }

        $items = $this->withRelations()->orderBy('sort_order')->get();

        return $this->success($items->map(fn (FeaturedReview $item) => $this->present($item))->filter()->values());
    }

    /** null = التقييم أو المعلم اختفى منذ الإضافة (أُخفي/حُذف) — يُستبعَد بصمت بدل كسر القسم */
    private function present(FeaturedReview $item): ?array
    {
        $review = $item->review;
        if (! $review || $review->is_hidden) {
            return null;
        }

        $teacher = $review->teacher;
        if (! $teacher) {
            return null;
        }

        $student = $review->student;

        return [
            'id' => $item->id,
            'reviewId' => $review->id,
            'rating' => (float) $review->rating,
            'comment' => $review->comment,
            'teacherId' => $teacher->id,
            'teacherName' => $teacher->user?->name,
            'teacherSlug' => $teacher->slug,
            'studentName' => $student?->user?->name ?? $review->reviewer_name,
            'studentGrade' => $student?->grade,
            'curriculumName' => $student?->curriculum?->name_ar,
        ];
    }
}
