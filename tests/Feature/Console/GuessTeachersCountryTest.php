<?php

namespace Tests\Feature\Console;

use App\Models\Country;
use App\Models\Teacher;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** teachers:guess-country — يقترح الدولة من المدينة والهاتف والمنطقة الزمنية، ويحفظ الواثق فقط مع --apply */
class GuessTeachersCountryTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        array_map('unlink', glob(storage_path('app/teachers-country-*.csv')) ?: []);

        parent::tearDown();
    }

    public function test_dry_run_saves_nothing(): void
    {
        $teacher = $this->teacher(city: 'مصر', phone: '+201020885367');

        $this->artisan('teachers:guess-country')->assertSuccessful();

        $this->assertNull($teacher->fresh()->country_id);
    }

    public function test_apply_saves_confident_guesses_only(): void
    {
        $byCity = $this->teacher(city: 'حمص، سورية', phone: '+963938113428');
        $byPhone = $this->teacher(phone: '+962781346407');
        $byTimezone = $this->teacher(timezone: 'Asia/Damascus');
        $conflict = $this->teacher(city: 'الاردن', phone: '+201020885367');
        $riyadhOnly = $this->teacher(timezone: 'Asia/Riyadh');
        $alreadySet = $this->teacher(city: 'مصر');
        $alreadySet->forceFill(['country_id' => $this->country('AE')])->save();
        $updatedAt = $byCity->fresh()->updated_at;

        $this->travel(1)->minutes();

        $this->artisan('teachers:guess-country --apply')
            ->expectsConfirmation('سيُحفظ country_id لـ 3 معلماً. متابعة؟', 'yes')
            ->assertSuccessful();

        $this->assertSame($this->country('SY'), $byCity->fresh()->country_id);
        $this->assertSame($this->country('JO'), $byPhone->fresh()->country_id);
        $this->assertSame($this->country('SY'), $byTimezone->fresh()->country_id);
        $this->assertNull($conflict->fresh()->country_id);
        $this->assertNull($riyadhOnly->fresh()->country_id);
        $this->assertSame($this->country('AE'), $alreadySet->fresh()->country_id);
        // تحديث مباشر لعمود country_id وحده
        $this->assertEquals($updatedAt, $byCity->fresh()->updated_at);
    }

    private function teacher(?string $city = null, ?string $phone = null, string $timezone = 'Asia/Riyadh'): Teacher
    {
        $user = User::factory()->teacher()->create(['phone' => $phone, 'timezone' => $timezone]);

        return Teacher::create(['user_id' => $user->id, 'teacher_type' => 'school', 'status' => 'verified', 'city' => $city]);
    }

    private function country(string $code): int
    {
        return Country::where('code', $code)->value('id')
            ?? Country::create(['code' => $code, 'name_ar' => ['SY' => 'سوريا', 'JO' => 'الأردن', 'EG' => 'مصر', 'AE' => 'الإمارات'][$code]])->id;
    }

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['SY', 'JO', 'EG', 'AE'] as $code) {
            $this->country($code);
        }
    }
}
