<?php

namespace Tests\Feature\Teacher;

use App\Models\Teacher;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * رابط ملف المعلم العام بالـ slug (من الاسم) بدل المعرّف الرقمي — والرقم يبقى مقبولاً
 * كي لا تنكسر الروابط المنشورة سابقاً في الإعلانات والرسائل.
 */
class TeacherSlugTest extends TestCase
{
    use RefreshDatabase;

    private function makeTeacher(string $name): Teacher
    {
        $user = User::factory()->teacher()->create(['name' => $name]);

        return Teacher::create(['user_id' => $user->id, 'teacher_type' => 'school', 'status' => 'verified']);
    }

    public function test_slug_is_generated_from_name_and_deduplicated(): void
    {
        $first = $this->makeTeacher('Eiad wajeh Jannod');
        $second = $this->makeTeacher('Eiad Wajeh Jannod');

        $this->assertSame('eiad-wajeh-jannod', $first->slug);
        $this->assertSame('eiad-wajeh-jannod-2', $second->slug);
    }

    public function test_arabic_and_numeric_names_get_a_non_numeric_slug(): void
    {
        $this->assertMatchesRegularExpression('/^[a-z0-9-]+$/', $this->makeTeacher('مركز النور')->slug);
        $this->assertSame('teacher-123', $this->makeTeacher('123')->slug);
        $this->assertSame('teacher-search', $this->makeTeacher('Search')->slug);
    }

    public function test_slug_does_not_change_when_name_changes(): void
    {
        $teacher = $this->makeTeacher('Old Name');
        $teacher->user->update(['name' => 'New Name']);
        $teacher->update(['bio' => 'x']);

        $this->assertSame('old-name', $teacher->fresh()->slug);
    }

    public function test_public_profile_resolves_by_slug_and_by_legacy_id(): void
    {
        $teacher = $this->makeTeacher('Eiad wajeh Jannod');

        $this->getJson('/api/teachers/eiad-wajeh-jannod')
            ->assertOk()
            ->assertJsonPath('data.id', $teacher->id)
            ->assertJsonPath('data.slug', 'eiad-wajeh-jannod');

        $this->getJson("/api/teachers/{$teacher->id}")
            ->assertOk()
            ->assertJsonPath('data.slug', 'eiad-wajeh-jannod');

        $this->getJson('/api/teachers/eiad-wajeh-jannod/packages')->assertOk();
        $this->getJson('/api/teachers/no-such-teacher')->assertNotFound();
    }

    public function test_search_results_include_slug(): void
    {
        $this->makeTeacher('Eiad wajeh Jannod');

        $this->getJson('/api/teachers/search')
            ->assertOk()
            ->assertJsonPath('data.0.slug', 'eiad-wajeh-jannod');
    }
}
