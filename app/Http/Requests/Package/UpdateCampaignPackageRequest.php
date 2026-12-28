<?php

namespace App\Http\Requests\Package;

/**
 * تعديل باقة حملة من الأدمن — نفس حقول الإنشاء كاملة (يُستبدل كل شيء بما فيه النوافذ)
 * عدا المعلم: الباقة تبقى باسم معلمها.
 */
class UpdateCampaignPackageRequest extends CreateCampaignPackageRequest
{
    public function rules(): array
    {
        $rules = parent::rules();
        unset($rules['teacher_id']);

        return $rules;
    }
}
