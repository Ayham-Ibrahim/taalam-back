<?php

namespace Tests\Feature\Booking;

use App\Models\Booking;
use App\Models\Package;
use App\Models\Student;
use App\Models\Subject;
use App\Models\Teacher;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BookingsExportTest extends TestCase
{
    use RefreshDatabase;

    private const XLSX = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    public function test_admin_and_accountant_can_export_bookings_to_excel(): void
    {
        $admin = User::factory()->admin()->create();
        $this->as($admin->createToken('t')->plainTextToken)
            ->get('/api/bookings/export?status=pending_teacher_confirmation')
            ->assertStatus(200)
            ->assertHeader('content-type', self::XLSX);

        $accountant = User::factory()->create(['role' => 'accountant']);
        $this->as($accountant->createToken('t')->plainTextToken)
            ->get('/api/bookings/export')
            ->assertStatus(200)
            ->assertHeader('content-type', self::XLSX);
    }

    public function test_teacher_and_student_cannot_export_bookings(): void
    {
        $this->as(User::factory()->teacher()->create()->createToken('t')->plainTextToken)
            ->getJson('/api/bookings/export')
            ->assertStatus(403);

        $this->as(User::factory()->student()->create()->createToken('t')->plainTextToken)
            ->getJson('/api/bookings/export')
            ->assertStatus(403);
    }

    public function test_bookings_list_filters_by_creation_date_inclusively(): void
    {
        $this->bookingCreatedOn('2026-11-01');
        $inRange = $this->bookingCreatedOn('2026-11-10');
        $lastDay = $this->bookingCreatedOn('2026-11-15');
        $this->bookingCreatedOn('2026-11-16');

        $admin = User::factory()->admin()->create();
        $ids = $this->as($admin->createToken('t')->plainTextToken)
            ->getJson('/api/bookings?date_from=2026-11-10&date_to=2026-11-15')
            ->assertStatus(200)
            ->json('data.*.id');

        $this->assertEqualsCanonicalizing([$inRange->id, $lastDay->id], $ids);
    }

    public function test_date_to_before_date_from_is_rejected(): void
    {
        $admin = User::factory()->admin()->create();
        $this->as($admin->createToken('t')->plainTextToken)
            ->getJson('/api/bookings/export?date_from=2026-11-10&date_to=2026-11-01')
            ->assertStatus(422);
    }

    public function test_unknown_status_is_rejected(): void
    {
        $admin = User::factory()->admin()->create();
        $this->as($admin->createToken('t')->plainTextToken)
            ->getJson('/api/bookings/export?status=bogus')
            ->assertStatus(422);
    }

    private function bookingCreatedOn(string $date): Booking
    {
        $teacher = Teacher::create([
            'user_id' => User::factory()->teacher()->create()->id,
            'teacher_type' => 'school',
            'status' => 'verified',
        ]);
        $student = Student::create(['user_id' => User::factory()->student()->create()->id, 'education_type' => 'school']);
        $package = Package::create([
            'teacher_id' => $teacher->id,
            'title' => 'باقة',
            'subject_id' => Subject::create(['code' => 'exp-'.uniqid(), 'name_ar' => 'مادة'])->id,
            'session_format' => 'individual',
            'capacity' => 1,
            'sessions_count' => 4,
            'teacher_price' => 100,
            'platform_margin_percent' => 60,
            'student_price' => 160,
            'platform_revenue' => 60,
            'status' => 'active',
            'approved_at' => now(),
        ]);

        $booking = Booking::create([
            'reference' => 'BK-'.strtoupper(uniqid()),
            'student_id' => $student->id,
            'teacher_id' => $teacher->id,
            'package_id' => $package->id,
            'amount_paid' => 160,
            'teacher_amount' => 100,
            'platform_amount' => 60,
            'margin_percent_snapshot' => 60,
            'sessions_total' => 4,
            'sessions_remaining' => 4,
            'status' => 'confirmed',
        ]);

        Booking::whereKey($booking->id)->update(['created_at' => "{$date} 12:00:00"]);

        return $booking;
    }
}
