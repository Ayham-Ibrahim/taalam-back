<?php

namespace App\Http\Resources\AcademicSupporter;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * باقة دعم واحدة فقط لعرض عام عبر رابط مشاركة مباشر — بلا أي كشف عن الداعم نفسه
 * (لا اسمه، لا بروفايله، لا باقاته الأخرى)، تماماً نفس حقول supportPackages
 * بـPublicAcademicSupporterResource حتى تعمل مكوّنات الواجهة الحالية بلا تعديل.
 */
class PublicSupportPackageResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'tier' => $this->tier,
            'description' => $this->description,
            'subjects' => $this->whenLoaded('subjects', fn () => $this->subjects->map(fn ($s) => ['id' => $s->id, 'name' => $s->name_ar])),
            'price' => (float) $this->student_price,
            'currency' => $this->currency,
        ];
    }
}
