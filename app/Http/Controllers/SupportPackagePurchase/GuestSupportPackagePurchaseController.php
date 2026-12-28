<?php

namespace App\Http\Controllers\SupportPackagePurchase;

use App\Http\Controllers\Controller;
use App\Http\Requests\SupportPackagePurchase\GuestPurchaseSupportPackageRequest;
use App\Models\SupportPackage;
use App\Services\GuestSupportPackagePurchaseService;
use Illuminate\Http\Request;

/**
 * شراء باقة دعم عبر رابط مشاركة بلا حساب — مساران عامّان بلا auth:sanctum: رمز تحقق على
 * رقم الهاتف عبر واتساب، ثم الشراء بالرمز (ينتهي برابط دفع Stripe فوراً).
 */
class GuestSupportPackagePurchaseController extends Controller
{
    public function __construct(private readonly GuestSupportPackagePurchaseService $guestPurchases) {}

    public function sendCode(Request $request, SupportPackage $supportPackage)
    {
        $data = $request->validate([
            'phone' => ['required', 'string', 'max:25', 'regex:/^\+?[0-9\s\-()]{7,24}$/'],
        ], [], ['phone' => 'رقم الهاتف']);

        $this->guestPurchases->sendCode($supportPackage, $data['phone'], $request->ip());

        return $this->success(null, 'أرسلنا رمز التحقق إلى رقمك عبر واتساب');
    }

    public function store(GuestPurchaseSupportPackageRequest $request, SupportPackage $supportPackage)
    {
        $data = $request->validated();

        $result = $this->guestPurchases->purchase(
            $supportPackage,
            $data['phone'],
            $data['code'],
            $data['name'],
            $data['coupon_code'] ?? null,
        );

        return $this->success([
            'purchase' => $result['purchase'],
            'checkout_url' => $result['checkout_url'],
        ], 'تم إنشاء طلب الاشتراك، أكمل الدفع لتأكيده', 201);
    }
}
