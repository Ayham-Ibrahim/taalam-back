<?php

namespace App\Http\Controllers;

use App\Http\Requests\Profile\UpdateMyProfileRequest;
use App\Http\Requests\Profile\UpdatePasswordRequest;
use App\Http\Requests\Profile\UploadAvatarRequest;
use App\Http\Resources\UserResource;
use App\Services\AuthService;
use Illuminate\Http\Request;

/** إجراءات المستخدم الحالي على حسابه الخاص، بصرف النظر عن الدور */
class ProfileController extends Controller
{
    public function __construct(private readonly AuthService $authService) {}

    public function uploadAvatar(UploadAvatarRequest $request)
    {
        $user = $this->authService->updateAvatar($request->user(), $request->file('avatar'));

        return $this->success(new UserResource($user), 'تم تحديث الصورة الشخصية بنجاح');
    }

    public function deleteAvatar(Request $request)
    {
        $user = $this->authService->deleteAvatar($request->user());

        return $this->success(new UserResource($user), 'تم حذف الصورة الشخصية بنجاح');
    }

    public function updateProfile(UpdateMyProfileRequest $request)
    {
        $data = $request->validated();

        // الرقم المقفل لا يُعاد حفظه ولو أُرسل بصيغة أخرى مكافئة
        if ($request->lockedPhone()) {
            unset($data['phone']);
        }

        $user = $this->authService->updateProfile($request->user(), $data);

        return $this->success(new UserResource($user), 'تم تحديث البيانات بنجاح');
    }

    public function updatePassword(UpdatePasswordRequest $request)
    {
        $this->authService->updatePassword(
            $request->user(),
            $request->validated('current_password'),
            $request->validated('password'),
        );

        return $this->success(null, 'تم تحديث كلمة المرور بنجاح');
    }
}
