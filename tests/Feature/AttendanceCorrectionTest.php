<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\StampCorrectionRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AttendanceCorrectionTest extends TestCase
{
    use RefreshDatabase;

    private function attendanceFor(User $user): Attendance
    {
        return Attendance::factory()->create([
            'user_id' => $user->id,
            'work_date' => '2026-11-09',
            'clock_in_at' => '2026-11-09 00:00:00',
            'clock_out_at' => '2026-11-09 09:00:00',
        ]);
    }

    private function input(array $overrides = []): array
    {
        return array_merge([
            'new_clock_in' => '09:30',
            'new_clock_out' => '18:30',
            'new_break_in' => ['12:00', '15:00'],
            'new_break_out' => ['12:30', '15:15'],
            'comment' => '打刻時刻に誤りがあったため',
        ], $overrides);
    }

    public function test_user_can_submit_correction_with_multiple_breaks(): void
    {
        $user = User::factory()->create();
        $attendance = $this->attendanceFor($user);

        $this->actingAs($user)
            ->post('/attendance/'.$attendance->id, $this->input())
            ->assertRedirect(route('attendance.show', $attendance->id));

        $this->assertDatabaseHas('stamp_correction_requests', [
            'attendance_id' => $attendance->id,
            'user_id' => $user->id,
            'requested_clock_in_at' => '2026-11-09 00:30:00',
            'requested_clock_out_at' => '2026-11-09 09:30:00',
            'status' => 'pending',
        ]);

        $this->assertDatabaseCount('correction_request_breaks', 2);
    }

    public function test_submitted_request_is_visible_to_admin_and_moves_to_approved_tab(): void
    {
        $user = User::factory()->create(['name' => '申請連携テスト社員']);
        $admin = User::factory()->create();
        $admin->forceFill(['role' => 'admin'])->save();
        $attendance = $this->attendanceFor($user);

        $this->actingAs($user)
            ->post('/attendance/'.$attendance->id, $this->input())
            ->assertRedirect();

        $request = StampCorrectionRequest::query()
            ->where('attendance_id', $attendance->id)
            ->firstOrFail();

        $this->get('/stamp_correction_request/list')
            ->assertOk()
            ->assertSee('承認待ち')
            ->assertSee('打刻時刻に誤りがあったため')
            ->assertSee(route('attendance.show', ['id' => $attendance->id]));

        $this->actingAs($admin)
            ->get(route('admin.correction.list'))
            ->assertOk()
            ->assertSee('申請連携テスト社員')
            ->assertSee('打刻時刻に誤りがあったため')
            ->assertSee(route('admin.correction.show', ['id' => $request->id]));

        $this->get(route('admin.correction.show', ['id' => $request->id]))
            ->assertOk()
            ->assertSee('09:30')
            ->assertSee('18:30')
            ->assertSee('打刻時刻に誤りがあったため');

        $this->post(route('admin.correction.approve', ['id' => $request->id]))
            ->assertRedirect();

        $this->actingAs($user)
            ->get('/stamp_correction_request/list')
            ->assertOk()
            ->assertSee('承認済み')
            ->assertSee('打刻時刻に誤りがあったため');

        $this->assertDatabaseHas('stamp_correction_requests', [
            'id' => $request->id,
            'status' => 'approved',
        ]);
    }

    public function test_original_attendance_remains_unchanged(): void
    {
        $user = User::factory()->create();
        $attendance = $this->attendanceFor($user);

        $this->actingAs($user)
            ->post('/attendance/'.$attendance->id, $this->input())
            ->assertRedirect();

        $this->assertDatabaseHas('attendances', [
            'id' => $attendance->id,
            'clock_in_at' => '2026-11-09 00:00:00',
            'clock_out_at' => '2026-11-09 09:00:00',
        ]);

        $this->get('/attendance/'.$attendance->id)
            ->assertOk()
            ->assertSeeText('承認待ちのため修正はできません。');
    }

    public function test_user_cannot_submit_duplicate_pending_request(): void
    {
        $user = User::factory()->create();
        $attendance = $this->attendanceFor($user);

        $this->actingAs($user)
            ->post('/attendance/'.$attendance->id, $this->input())
            ->assertRedirect();

        $this->post('/attendance/'.$attendance->id, $this->input())
            ->assertSessionHasErrors([
                'comment' => 'この勤怠には承認待ちの申請があります。',
            ]);

        $this->assertDatabaseCount('stamp_correction_requests', 1);
    }

    public function test_user_cannot_correct_another_users_attendance(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $attendance = $this->attendanceFor($other);

        $this->actingAs($user)
            ->post('/attendance/'.$attendance->id, $this->input())
            ->assertNotFound();

        $this->assertDatabaseCount('stamp_correction_requests', 0);
    }

    public function test_guest_cannot_submit_correction(): void
    {
        $user = User::factory()->create();
        $attendance = $this->attendanceFor($user);

        $this->post('/attendance/'.$attendance->id, $this->input())
            ->assertRedirect(route('login'));
    }

    public function test_admin_cannot_submit_user_correction(): void
    {
        $admin = User::factory()->create();
        $admin->forceFill(['role' => 'admin'])->save();

        $attendance = $this->attendanceFor(
            User::factory()->create()
        );

        $this->actingAs($admin)
            ->post('/attendance/'.$attendance->id, $this->input())
            ->assertForbidden();
    }

    public function test_comment_is_required(): void
    {
        $user = User::factory()->create();
        $attendance = $this->attendanceFor($user);

        $this->actingAs($user)
            ->post('/attendance/'.$attendance->id, $this->input([
                'comment' => '',
            ]))
            ->assertSessionHasErrors('comment');

        $this->assertDatabaseCount('stamp_correction_requests', 0);
    }

    public function test_missing_comment_keeps_fn029_exact_message(): void
    {
        $user = User::factory()->create();
        $attendance = $this->attendanceFor($user);

        $this->actingAs($user)
            ->post('/attendance/'.$attendance->id, $this->input([
                'comment' => '',
            ]))
            ->assertSessionHasErrors([
                'comment' => '備考を記入してください',
            ]);

        $this->assertDatabaseCount('stamp_correction_requests', 0);
    }

    public function test_invalid_clock_format_is_rejected_without_creating_request(): void
    {
        $user = User::factory()->create();
        $attendance = $this->attendanceFor($user);

        $this->actingAs($user)
            ->post('/attendance/'.$attendance->id, $this->input([
                'new_clock_in' => '8:00',
                'new_clock_out' => '18:3',
            ]))
            ->assertSessionHasErrors([
                'new_clock_in' => '出勤時刻はHH:mm形式で入力してください',
                'new_clock_out' => '退勤時刻はHH:mm形式で入力してください',
            ]);

        $this->assertDatabaseCount('stamp_correction_requests', 0);
    }

    public function test_invalid_break_time_formats_have_japanese_messages(): void
    {
        $user = User::factory()->create();
        $attendance = $this->attendanceFor($user);

        $this->actingAs($user)
            ->post('/attendance/'.$attendance->id, $this->input([
                'new_break_in' => ['12:0'],
                'new_break_out' => ['13:0'],
            ]))
            ->assertSessionHasErrors([
                'new_break_in.0' => '休憩開始時刻はHH:mm形式で入力してください',
                'new_break_out.0' => '休憩終了時刻はHH:mm形式で入力してください',
            ]);

        $this->assertDatabaseCount('stamp_correction_requests', 0);
    }

    public function test_admin_is_forbidden_even_if_correction_input_is_invalid(): void
    {
        $admin = User::factory()->create();
        $admin->forceFill(['role' => 'admin'])->save();
        $attendance = $this->attendanceFor(User::factory()->create());

        $this->actingAs($admin)
            ->post('/attendance/'.$attendance->id, ['comment' => ''])
            ->assertForbidden();

        $this->assertDatabaseCount('stamp_correction_requests', 0);
    }

    public function test_another_users_attendance_is_not_found_before_input_validation(): void
    {
        $user = User::factory()->create();
        $attendance = $this->attendanceFor(User::factory()->create());

        $this->actingAs($user)
            ->post('/attendance/'.$attendance->id, ['comment' => ''])
            ->assertNotFound();

        $this->assertDatabaseCount('stamp_correction_requests', 0);
    }

    public function test_equal_clock_in_and_out_are_rejected(): void
    {
        $user = User::factory()->create();
        $attendance = $this->attendanceFor($user);

        $this->actingAs($user)
            ->post('/attendance/'.$attendance->id, $this->input([
                'new_clock_in' => '09:00',
                'new_clock_out' => '09:00',
            ]))
            ->assertSessionHasErrors([
                'new_clock_in' => '出勤時間もしくは退勤時間が不適切な値です',
            ]);
    }

    public function test_break_outside_working_hours_is_rejected(): void
    {
        $user = User::factory()->create();
        $attendance = $this->attendanceFor($user);

        $this->actingAs($user)
            ->post('/attendance/'.$attendance->id, $this->input([
                'new_break_in' => ['08:00'],
                'new_break_out' => ['08:30'],
            ]))
            ->assertSessionHasErrors('new_break_in.0');

        $this->assertDatabaseCount('stamp_correction_requests', 0);
    }

    public function test_clock_in_after_clock_out_is_rejected(): void
    {
        $user = User::factory()->create();
        $attendance = $this->attendanceFor($user);

        $this->actingAs($user)
            ->post('/attendance/'.$attendance->id, $this->input([
                'new_clock_in' => '18:00',
                'new_clock_out' => '09:00',
                'new_break_in' => [],
                'new_break_out' => [],
            ]))
            ->assertSessionHasErrors([
                'new_clock_in' => '出勤時間もしくは退勤時間が不適切な値です',
            ]);

        $this->assertDatabaseCount('stamp_correction_requests', 0);
    }

    public function test_break_start_after_clock_out_has_expected_message(): void
    {
        $user = User::factory()->create();
        $attendance = $this->attendanceFor($user);

        $this->actingAs($user)
            ->post('/attendance/'.$attendance->id, $this->input([
                'new_break_in' => ['19:00'],
                'new_break_out' => ['19:30'],
            ]))
            ->assertSessionHasErrors([
                'new_break_in.0' => '休憩時間が不適切な値です',
            ]);
    }

    public function test_break_end_after_clock_out_has_expected_message(): void
    {
        $user = User::factory()->create();
        $attendance = $this->attendanceFor($user);

        $this->actingAs($user)
            ->post('/attendance/'.$attendance->id, $this->input([
                'new_break_in' => ['17:30'],
                'new_break_out' => ['19:00'],
            ]))
            ->assertSessionHasErrors([
                'new_break_out.0' => '休憩時間もしくは退勤時間が不適切な値です',
            ]);
    }
}
