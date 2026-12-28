<?php

namespace App\Http\Controllers\Package;

use App\Http\Controllers\Controller;
use App\Http\Requests\Package\CreateCampaignPackageRequest;
use App\Http\Requests\Package\UpdateCampaignPackageRequest;
use App\Http\Resources\Package\AdminPackageResource;
use App\Http\Resources\Package\StudentPackageResource;
use App\Models\Campaign;
use App\Models\Package;
use App\Models\Teacher;
use App\Models\User;
use App\Services\BookingService;
use App\Services\PackageService;
use Illuminate\Http\Request;

/**
 * باقات الحملة المخفضة: الأدمن ينشئها باسم معلم ويربطها بحملة، ورابط الحملة يعرضها للجميع
 * (الحجز لمن تقبله الحملة — Campaign::admits). تعطيلها وتفعيلها عبر مسارات الباقات العادية
 * (packages/{id}/disable|enable) للأدمن وحده.
 */
class CampaignPackageController extends Controller
{
    public function __construct(
        private readonly PackageService $packageService,
        private readonly BookingService $bookingService,
    ) {}

    /**
     * صفحة رابط الحملة — عامة بلا auth:sanctum (التوكن إن أُرسل يُقرأ يدوياً). viewer.state:
     * guest (يسجّل كحساب حملة ليحجز) | not_student | not_eligible (حملة للحسابات الجديدة
     * وهو ليس منها) | used (استنفد حجوزاته) | eligible. uses_left: null = بلا حد.
     * not_student/not_eligible لا تصلهما الباقات أصلاً — الحملة ليست موجهة لهما.
     */
    public function forCampaign(Request $request, string $slug)
    {
        $campaign = Campaign::where('slug', $slug)->firstOrFail();
        $isOpen = $campaign->isOpen();
        $viewer = $this->viewerState($request->user('sanctum'), $campaign);
        $showPackages = $isOpen && ! in_array($viewer['state'], ['not_student', 'not_eligible'], true);

        return $this->success([
            'campaign' => [
                'name' => $campaign->name,
                'slug' => $campaign->slug,
                'is_open' => $isOpen,
                'audience' => $campaign->audience,
                'max_uses_per_user' => $campaign->max_uses_per_user,
            ],
            'viewer' => $viewer,
            'packages' => $showPackages ? $this->packagesPayload($request, $campaign) : [],
        ]);
    }

    /** عروض حملة الحساب نفسه في لوحته (/campaign-offers) — right_used: استنفد حجوزاته منها */
    public function index(Request $request)
    {
        $user = $request->user();

        abort_unless($user->isFromCampaign(), 403, 'باقات الحملة متاحة لحسابات الحملة فقط');

        $campaign = $user->loadMissing('campaign')->campaign;
        $viewer = $this->viewerState($user, $campaign);

        return $this->success([
            'campaign' => ['name' => $campaign->name, 'slug' => $campaign->slug, 'is_open' => $campaign->isOpen()],
            'right_used' => $viewer['state'] === 'used',
            'uses_left' => $viewer['uses_left'],
            'packages' => $campaign->isOpen() ? $this->packagesPayload($request, $campaign) : [],
        ]);
    }

    public function store(CreateCampaignPackageRequest $request)
    {
        $teacher = Teacher::findOrFail($request->validated('teacher_id'));

        $package = $this->packageService->createCampaignPackage($teacher, $request->user(), $request->validated());

        return $this->success(new AdminPackageResource($package), 'تم إنشاء باقة الحملة وإبلاغ المعلم', 201);
    }

    public function update(UpdateCampaignPackageRequest $request, Package $package)
    {
        $package = $this->packageService->updateCampaignPackage($package, $request->user(), $request->validated());

        return $this->success(new AdminPackageResource($package), 'تم تعديل باقة الحملة');
    }

    /** ربط باقة حملة بحملتها أو نقلها لأخرى — الباقات السابقة لإعداد الحملات تبقى مخفية حتى تُربط */
    public function assignCampaign(Request $request, Package $package)
    {
        abort_unless($request->user()->isAdmin(), 403);
        abort_unless($package->isCampaign(), 422, 'هذه ليست باقة حملة');

        $data = $request->validate([
            'campaign_id' => ['required', 'integer', 'exists:campaigns,id'],
        ], [], ['campaign_id' => 'الحملة']);

        $package = $this->packageService->assignCampaign($package, $request->user(), (int) $data['campaign_id']);

        return $this->success(new AdminPackageResource($package), 'تم ربط الباقة بالحملة');
    }

    /** @return array{state: string, uses_left: int|null} */
    private function viewerState(?User $user, Campaign $campaign): array
    {
        if (! $user) {
            return ['state' => 'guest', 'uses_left' => $campaign->max_uses_per_user];
        }

        $student = $user->loadMissing('student')->student;

        if (! $student) {
            return ['state' => 'not_student', 'uses_left' => null];
        }

        if (! $campaign->admits($user)) {
            return ['state' => 'not_eligible', 'uses_left' => null];
        }

        $left = $this->bookingService->campaignUsesLeft($student, $campaign);

        return ['state' => $left === 0 ? 'used' : 'eligible', 'uses_left' => $left];
    }

    private function packagesPayload(Request $request, Campaign $campaign): array
    {
        return Package::query()
            ->campaignAudience()
            ->where('campaign_id', $campaign->id)
            ->bookable()
            ->whereHas('teacher', fn ($q) => $q->where('status', 'verified'))
            ->with(['subject:id,name_ar', 'curricula:id,name_ar', 'stages', 'schedules', 'teacher:id,user_id,slug', 'teacher.user:id,name,avatar_path'])
            ->latest()
            ->get()
            ->map(fn (Package $package) => [
                ...(new StudentPackageResource($package))->resolve($request),
                'teacher' => [
                    'id' => $package->teacher->id,
                    'slug' => $package->teacher->slug,
                    'name' => $package->teacher->user?->name,
                    'avatar_path' => $package->teacher->user?->avatar_path,
                ],
            ])
            ->values()
            ->all();
    }
}
