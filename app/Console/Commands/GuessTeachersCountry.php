<?php

namespace App\Console\Commands;

use App\Models\Country;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumberUtil;

/**
 * يقترح دولة (teachers.country_id) للمعلمين المسجلين قبل إضافة حقل الدولة، من بياناتهم الموجودة:
 *
 * 1. city — النص الحر الذي كتبه المعلم ("مصر"، "حمص، سوريا") إن احتوى اسم دولة.
 * 2. الهاتف الدولي — رقم محفوظ برمز دولة صريح (+، 00، أو 11 رقماً فأكثر).
 * 3. الهاتف المحلي — رقم بلا رمز دولة، دولته خمّنها PhoneNormalizer (أضعف).
 * 4. المنطقة الزمنية لحساب المستخدم — عدا Asia/Riyadh: القيمة الافتراضية لمن لم تتحدّث منطقته.
 *
 * تُختار أول دولة بهذا الترتيب. "متعارض" إن اختلف المصدران القويان (1 و2)، أو كانت الدولة من الهاتف
 * المحلي وخالفتها المنطقة الزمنية — لا يُحفظ ويُراجع يدوياً. المنطقة الزمنية وحدها لا تنقض مصدراً قوياً
 * (UTC+3 مثلاً يظهر Asia/Baghdad لمعلم في دمشق).
 *
 * افتراضياً عرض فقط بلا أي حفظ. --apply يحفظ الحالات "الواثقة" وحدها، ولمن country_id فارغ فقط،
 * بتحديث مباشر لعمود country_id وحده (بلا updated_at ولا أحداث الموديل). كل تشغيل يكتب ملف CSV
 * بالنتيجة في storage/app، ومع --apply قائمة المعرّفات المحفوظة — للتراجع الدقيق إن لزم.
 */
class GuessTeachersCountry extends Command
{
    protected $signature = 'teachers:guess-country {--apply : حفظ الدول الواثقة فعلاً (بدونه عرض فقط)}';

    protected $description = 'يقترح دولة المعلمين بلا country_id من المدينة والهاتف والمنطقة الزمنية — عرض فقط ما لم يُمرَّر --apply';

    /** المنطقة الزمنية ← رمز الدولة. Asia/Riyadh مستبعدة عمداً (افتراضية) */
    private const TIMEZONES = [
        'Asia/Dubai' => 'AE', 'Asia/Kuwait' => 'KW', 'Asia/Qatar' => 'QA', 'Asia/Bahrain' => 'BH',
        'Asia/Muscat' => 'OM', 'Asia/Amman' => 'JO', 'Asia/Damascus' => 'SY', 'Africa/Cairo' => 'EG',
        'Asia/Beirut' => 'LB', 'Asia/Baghdad' => 'IQ', 'Asia/Gaza' => 'PS', 'Asia/Hebron' => 'PS',
        'Asia/Aden' => 'YE', 'Africa/Tripoli' => 'LY', 'Africa/Tunis' => 'TN', 'Africa/Algiers' => 'DZ',
        'Africa/Casablanca' => 'MA', 'Africa/Khartoum' => 'SD', 'Africa/Mogadishu' => 'SO',
        'Africa/Djibouti' => 'DJ', 'Indian/Comoro' => 'KM', 'Africa/Nouakchott' => 'MR',
    ];

    /** أسماء بديلة تُكتب بها الدولة في city غير name_ar — بعد normalize */
    private const ALIASES = [
        'SY' => ['سوريه'],
        'AE' => ['دبي', 'ابوظبي', 'ابو ظبي', 'الشارقه'],
        'SA' => ['السعوديه'],
        'OM' => ['سلطنه عمان'],
    ];

    /** أسماء دول لا تُطابَق وحدها: "عمان" تُكتب لعمّان عاصمة الأردن أيضاً */
    private const AMBIGUOUS = ['عمان'];

    public function handle(): int
    {
        $countries = Country::query()->get(['id', 'code', 'name_ar'])->keyBy('code');
        $names = $this->countryNames($countries);

        $teachers = DB::table('teachers')
            ->join('users', 'users.id', '=', 'teachers.user_id')
            ->whereNull('teachers.country_id')
            ->whereNull('teachers.deleted_at')
            ->orderBy('teachers.id')
            ->get(['teachers.id', 'users.name', 'teachers.city', 'users.phone', 'users.normalized_phone', 'users.timezone']);

        if ($teachers->isEmpty()) {
            $this->info('لا يوجد معلمون بلا دولة.');

            return self::SUCCESS;
        }

        $rows = $teachers->map(fn ($t) => $this->guess($t, $names, $countries));

        $this->table(
            ['ID', 'المعلم', 'المدينة', 'الهاتف', 'المنطقة الزمنية', 'المقترح', 'المصدر', 'الحالة'],
            $rows->map(fn (array $r) => [$r['id'], $r['name'], $r['city'], $r['phone'], $r['timezone'], $r['country'], $r['source'], $r['status']])->all(),
        );

        $counts = $rows->countBy('status');
        $this->info(sprintf('الإجمالي: %d — واثق: %d، متعارض: %d، غير معروف: %d',
            $rows->count(), $counts['واثق'] ?? 0, $counts['متعارض'] ?? 0, $counts['غير معروف'] ?? 0));
        $this->line('توزيع الواثقين: '.$rows->where('status', 'واثق')->countBy('country')->sortDesc()->map(fn ($c, $k) => "{$k} {$c}")->implode('، '));

        $stamp = now()->format('Y-m-d_His');
        $this->info('ملف النتيجة: '.$this->writeCsv("teachers-country-guess_{$stamp}.csv", $rows));

        if (! $this->option('apply')) {
            $this->warn('عرض فقط — لم يُحفظ شيء. للحفظ أعد التشغيل مع --apply');

            return self::SUCCESS;
        }

        $confident = $rows->where('status', 'واثق');

        if (! $this->confirm("سيُحفظ country_id لـ {$confident->count()} معلماً. متابعة؟")) {
            $this->warn('أُلغي — لم يُحفظ شيء.');

            return self::SUCCESS;
        }

        $applied = collect();

        DB::transaction(function () use ($confident, $countries, $applied) {
            foreach ($confident as $row) {
                // whereNull: لا يكتب فوق دولة اختارها المعلم بين العرض والحفظ
                $updated = DB::table('teachers')
                    ->where('id', $row['id'])
                    ->whereNull('country_id')
                    ->update(['country_id' => $countries[$row['code']]->id]);

                if ($updated) {
                    $applied->push($row);
                }
            }
        });

        $this->info("حُفظت دولة {$applied->count()} معلماً.");
        $this->info('قائمة المحفوظين (للتراجع): '.$this->writeCsv("teachers-country-applied_{$stamp}.csv", $applied));

        return self::SUCCESS;
    }

    private function guess(object $t, array $names, Collection $countries): array
    {
        $fromCity = $this->fromCity($t->city, $names);
        [$fromPhone, $phoneExplicit] = $this->fromPhone($t->phone, $t->normalized_phone);
        $fromTimezone = self::TIMEZONES[$t->timezone] ?? null;

        // دولة الهاتف خارج جدول الدول (مثلاً GB) لا تصلح اقتراحاً
        $phoneCode = $fromPhone && $countries->has($fromPhone) ? $fromPhone : null;

        $candidates = array_filter([
            'المدينة' => $fromCity,
            'الهاتف' => $phoneExplicit ? $phoneCode : null,
            'الهاتف المحلي' => $phoneExplicit ? null : $phoneCode,
            'المنطقة الزمنية' => $fromTimezone,
        ]);

        $code = reset($candidates) ?: null;
        $source = $code ? array_key_first($candidates) : '—';

        $conflict = ($fromCity && $phoneExplicit && $fromPhone && $fromCity !== $fromPhone)
            || ($source === 'الهاتف المحلي' && $fromTimezone && $fromTimezone !== $code);

        return [
            'id' => $t->id,
            'name' => $t->name,
            'city' => $t->city ?? '',
            'phone' => $t->phone ?? '',
            'timezone' => $t->timezone ?? '',
            'cityCountry' => $fromCity ?? '',
            'phoneCountry' => $fromPhone ?? '',
            'timezoneCountry' => $fromTimezone ?? '',
            'code' => $code,
            'country' => $code ? $countries[$code]->name_ar : '',
            'source' => $source,
            'status' => ! $code ? 'غير معروف' : ($conflict ? 'متعارض' : 'واثق'),
        ];
    }

    /** أول دولة يرد اسمها في نص المدينة */
    private function fromCity(?string $city, array $names): ?string
    {
        $text = $this->normalize((string) $city);

        if ($text === '') {
            return null;
        }

        foreach ($names as $name => $code) {
            if (str_contains($text, $name)) {
                return $code;
            }
        }

        return null;
    }

    /**
     * @return array{0: ?string, 1: bool} [رمز دولة الرقم، هل رمز الدولة صريح في الرقم المحفوظ]
     */
    private function fromPhone(?string $phone, ?string $normalized): array
    {
        if (! $normalized) {
            return [null, false];
        }

        $util = PhoneNumberUtil::getInstance();

        try {
            $region = $util->getRegionCodeForNumber($util->parse('+'.$normalized, null));
        } catch (NumberParseException) {
            return [null, false];
        }

        $digits = preg_replace('/\D/', '', (string) $phone);
        $explicit = str_starts_with(trim((string) $phone), '+')
            || str_starts_with($digits, '00')
            || (strlen($digits) >= 11 && $digits[0] !== '0');

        return [$region, $explicit];
    }

    /** اسم الدولة (بعد normalize) ← رمزها، الأطول أولاً كي لا يسبق اسمٌ قصير اسماً يحتويه */
    private function countryNames(Collection $countries): array
    {
        $names = [];

        foreach ($countries as $country) {
            $names[$this->normalize($country->name_ar)] = $country->code;
            // "الأردن" تُكتب أيضاً "اردن" بلا أل التعريف
            $names[$this->normalize(preg_replace('/^ال/u', '', $country->name_ar))] = $country->code;
        }

        foreach (self::ALIASES as $code => $aliases) {
            foreach ($aliases as $alias) {
                $names[$alias] = $code;
            }
        }

        $names = array_diff_key($names, array_flip(self::AMBIGUOUS));
        uksort($names, fn ($a, $b) => mb_strlen($b) <=> mb_strlen($a));

        return $names;
    }

    private function normalize(string $text): string
    {
        $text = preg_replace('/[\x{064B}-\x{0652}\x{0640}]/u', '', $text); // تشكيل وتطويل

        return trim(strtr($text, ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ة' => 'ه', 'ى' => 'ي']));
    }

    private function writeCsv(string $file, Collection $rows): string
    {
        $path = storage_path("app/{$file}");
        $handle = fopen($path, 'w');
        fwrite($handle, "\xEF\xBB\xBF"); // BOM ليقرأ Excel العربية
        fputcsv($handle, ['id', 'name', 'city', 'phone', 'timezone', 'city_country', 'phone_country', 'timezone_country', 'suggested_code', 'suggested_country', 'source', 'status']);

        foreach ($rows as $r) {
            fputcsv($handle, [$r['id'], $r['name'], $r['city'], $r['phone'], $r['timezone'], $r['cityCountry'], $r['phoneCountry'], $r['timezoneCountry'], $r['code'], $r['country'], $r['source'], $r['status']]);
        }

        fclose($handle);

        return $path;
    }
}
