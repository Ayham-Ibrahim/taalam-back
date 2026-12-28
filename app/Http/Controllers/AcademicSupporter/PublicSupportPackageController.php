<?php

namespace App\Http\Controllers\AcademicSupporter;

use App\Http\Controllers\Controller;
use App\Http\Resources\AcademicSupporter\PublicSupportPackageResource;
use App\Models\SupportPackage;

/**
 * رابط مشاركة مباشر لباقة دعم واحدة بعينها — بلا تسجيل دخول، وبلا أي تصفّح عام
 * للداعم نفسه (قرار عمل سابق: "لا يظهر هذا الكارد للعامة"، راجع
 * AcademicSupporterSearchController). من يملك رابط باقة بعينها فقط يصل لها —
 * لا رابط يكشف باقي باقات الداعم أو بروفايله.
 */
class PublicSupportPackageController extends Controller
{
    public function show(SupportPackage $supportPackage)
    {
        abort_unless($supportPackage->status === 'active', 404);

        $supportPackage->load('subjects:id,name_ar');

        return $this->success(new PublicSupportPackageResource($supportPackage));
    }
}
