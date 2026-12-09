<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class StoreHeroImageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->isAdmin();
    }

    public function rules(): array
    {
        return [
            'image' => ['required', 'image', 'max:5120', 'mimes:jpeg,jpg,png'],
            // خلفية ثانية اختيارية — حالياً نمط "عرض خاص" فقط: image تبقى صورة
            // الباقة (ثمبنيل داخل البطاقة)، background_image لوحة الخلفية كاملة
            'background_image' => ['nullable', 'image', 'max:5120', 'mimes:jpeg,jpg,png'],
            'type' => ['nullable', 'string', 'in:photo,package_offer,campaign_countdown,subject_picker,featured_teachers'],
            // required_if يفرض وجود package_id فقط لما النمط عرض باقة، لا لصورة عادية
            'package_id' => ['required_if:type,package_offer', 'nullable', 'integer', 'exists:packages,id'],
            // سعر قديم وهمي يُدخَل يدوياً لعرضه مشطوباً فوق سعر الباقة الحقيقي — نمط
            // "عرض خاص" فقط، لا علاقة له بسعر الباقة الفعلي بقاعدة البيانات
            'old_price' => ['nullable', 'numeric', 'min:0'],
            // لون خلفية الوسم/الزر — متاحان لكل الأنماط، فاضي = اللون الافتراضي بالفرونت
            'tag_color' => ['nullable', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'button_color' => ['nullable', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            // حقول نمط "حملة/عدّ تنازلي" — العنوان والوصف والشارة اختيارية (تستبدل نص
            // الهيرو الافتراضي لو مُلئت)، الخصم وتاريخ الانتهاء إلزاميان له تحديداً
            'badge_text' => ['nullable', 'string', 'max:100'],
            'heading' => ['nullable', 'string', 'max:200'],
            'subtitle' => ['nullable', 'string', 'max:500'],
            'discount_percent' => ['required_if:type,campaign_countdown', 'nullable', 'integer', 'min:1', 'max:99'],
            'ends_at' => ['required_if:type,campaign_countdown', 'nullable', 'date', 'after:now'],
            'cta_link' => ['nullable', 'string', 'max:255'],
            // نمط "اختيار سريع للمواد" — تلقائي بالكامل (الأكثر اشتراكاً)، بلا اختيار
            // يدوي؛ العدد فقط اختياري للتحكم بعدد الأزرار الظاهرة
            'subject_count' => ['nullable', 'integer', 'min:1', 'max:8'],
            // نمط "صورة عادية" — حتى زرّي CTA اختياريان، كل واحد بنص ورابط ولون
            // خلفية خاص به؛ اللون اختياري أيضاً (يُطبَّق لون افتراضي بالفرونت إن غاب)
            'ctas' => ['nullable', 'array', 'max:2'],
            'ctas.*.label' => ['nullable', 'string', 'max:50'],
            'ctas.*.link' => ['nullable', 'string', 'max:255'],
            'ctas.*.color' => ['nullable', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
        ];
    }

    public function messages(): array
    {
        return [
            'image.required' => 'يرجى اختيار صورة',
            'image.image' => 'الملف يجب أن يكون صورة',
            'image.max' => 'حجم الصورة لا يجب أن يتجاوز 5 ميغابايت',
            'image.mimes' => 'صيغة الصورة يجب أن تكون jpeg أو jpg أو png',
            'background_image.image' => 'ملف الخلفية يجب أن يكون صورة',
            'background_image.max' => 'حجم صورة الخلفية لا يجب أن يتجاوز 5 ميغابايت',
            'background_image.mimes' => 'صيغة صورة الخلفية يجب أن تكون jpeg أو jpg أو png',
            'type.in' => 'نمط غير صالح',
            'package_id.required_if' => 'يرجى اختيار باقة لهذا النمط',
            'package_id.exists' => 'الباقة المختارة غير موجودة',
            'discount_percent.required_if' => 'يرجى إدخال نسبة الخصم',
            'ends_at.required_if' => 'يرجى إدخال موعد انتهاء العرض',
            'ends_at.after' => 'موعد انتهاء العرض يجب أن يكون بالمستقبل',
            'ctas.max' => 'يمكن إضافة زرّين دعوة لإجراء كحد أقصى',
            'ctas.*.color.regex' => 'لون الزر يجب أن يكون كود hex صالح مثل #3B5998',
            'old_price.numeric' => 'السعر القديم يجب أن يكون رقماً',
            'tag_color.regex' => 'لون الوسم يجب أن يكون كود hex صالح مثل #3B5998',
            'button_color.regex' => 'لون الزر يجب أن يكون كود hex صالح مثل #3B5998',
        ];
    }
}
