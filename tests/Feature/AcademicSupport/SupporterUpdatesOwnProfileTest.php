<?php

namespace Tests\Feature\AcademicSupport;

use App\Models\AcademicSupporter;
use App\Models\Major;
use App\Models\University;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * university_id وmajor_id كانا مفقودين من rules() بـUpdateAcademicSupporterProfileRequest
 * — فكان validated() يرميهما صامتاً، والطلب ينجح (200) بلا أي تغيير فعلي بقاعدة البيانات.
 */
class SupporterUpdatesOwnProfileTest extends TestCase
{
    use RefreshDatabase;

    public function test_supporter_can_update_their_own_university_and_major(): void
    {
        $supporter = $this->supporter();
        $university = University::create(['name_ar' => 'جامعة دمشق']);
        $major = Major::create(['name_ar' => 'هندسة معلوماتية']);

        $this->actingAs($supporter->user)->putJson("/api/academic-supporters/{$supporter->id}", [
            'bio' => 'نبذة جديدة',
            'university_id' => $university->id,
            'major_id' => $major->id,
        ])->assertOk();

        $fresh = $supporter->fresh();
        $this->assertSame('نبذة جديدة', $fresh->bio);
        $this->assertSame($university->id, $fresh->university_id);
        $this->assertSame($major->id, $fresh->major_id);
    }

    private function supporter(): AcademicSupporter
    {
        $user = User::factory()->create(['role' => 'academic_support']);

        return AcademicSupporter::create(['user_id' => $user->id, 'status' => 'active']);
    }
}
