<?php

namespace Tests\Feature;

use App\Models\HandlingGroup;
use App\Models\Task;
use App\Models\TaskCategory;
use App\Models\User;
use App\Http\Controllers\TaskPlannerController as TaskPlannerControllerStatuses;
use App\Services\TaskAlertService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Dua alur WhatsApp task yang terpisah:
 * - cron 08:00 (TaskAlertService): lewat tenggat + hari ini + besok, diatur alert_type,
 *   Waiting Approval dilewati;
 * - notifikasi langsung (TaskWhatsAppNotifier): approve/done, reject, batal,
 *   tenggat diubah, mention — tidak diatur alert_type.
 */
class TaskWhatsAppEventTest extends TestCase
{
    use RefreshDatabase;

    private User $creator;

    private User $budi;

    private User $wira;

    private TaskCategory $category;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-11-30 08:00:00'));
        config([
            'services.wabaileys.url' => 'https://wa.test',
            'services.wabaileys.api_key' => 'key',
            'services.wabaileys.sender_phone' => '628111',
        ]);
        Http::fake();

        $this->creator = $this->user('anisah', 'Anisah', '081100000001');
        $this->budi = $this->user('budi', 'Budi', '081100000002');
        $this->wira = $this->user('wira', 'Wira', '081100000003');
        $this->category = TaskCategory::create(['name' => 'Follow Up']);
    }

    private function user(string $username, string $name, string $phone): User
    {
        return User::create([
            'username' => $username, 'full_name' => $name, 'email' => $username.'@has.com',
            'password' => bcrypt('x'), 'role' => 'Admin', 'phone_number' => $phone,
        ]);
    }

    private function task(array $attrs = [], array $assignees = []): Task
    {
        $task = Task::create($attrs + [
            'creator_id' => $this->creator->id, 'category_id' => $this->category->id,
            'title' => 'Cek penawaran', 'due_date' => '2026-12-05', 'status' => 'todo',
            'alert_type' => 'none', 'alert_target' => 'personal',
            'requires_approval' => $assignees !== [],
        ]);
        $task->assignees()->sync(array_map(fn (User $u) => $u->id, $assignees ?: [$this->budi]));

        return $task;
    }

    /** @return array<int, array{to: ?string, group: ?string, message: string}> */
    private function sent(): array
    {
        return Http::recorded()->map(fn ($pair) => [
            'to' => $pair[0]['to'] ?? null,
            'group' => $pair[0]['groupJid'] ?? null,
            'message' => $pair[0]['message'],
        ])->values()->all();
    }

    // ---- Cron 08:00 ----

    public function test_cron_sends_today_tomorrow_skips_overdue_waiting_approval_and_none(): void
    {
        $overdue = $this->task(['title' => 'Lama', 'due_date' => '2026-10-01', 'alert_type' => 'whatsapp']);
        $today = $this->task(['title' => 'Hari ini', 'due_date' => '2026-11-30', 'alert_type' => 'whatsapp']);
        $tomorrow = $this->task(['title' => 'Besok', 'due_date' => '2026-12-01', 'alert_type' => 'whatsapp']);
        $this->task(['title' => 'Lusa', 'due_date' => '2026-12-02', 'alert_type' => 'whatsapp']);
        $this->task(['title' => 'Menunggu', 'due_date' => '2026-11-29', 'alert_type' => 'whatsapp', 'status' => 'waiting_approval']);
        $this->task(['title' => 'Tanpa alert', 'due_date' => '2026-11-29', 'alert_type' => 'none']);
        $this->task(['title' => 'Selesai', 'due_date' => '2026-11-29', 'alert_type' => 'whatsapp', 'status' => 'done']);

        $result = app(TaskAlertService::class)->sendAlerts();

        // Lewat tenggat sementara dinonaktifkan: hanya hari ini + besok.
        $this->assertSame(2, $result['total']);
        $messages = collect($this->sent())->pluck('message');
        $byTitle = fn (string $title) => $messages->first(fn ($m) => str_contains($m, 'Judul: '.$title));
        $this->assertNull($byTitle('Lama'));
        // Bila diaktifkan kembali:
        // $this->assertStringStartsWith('TUGAS MELEWATI TENGGAT', $byTitle('Lama'));
        // $this->assertStringContainsString('sudah melewati tenggat 60 hari', $byTitle('Lama'));
        $this->assertStringStartsWith('REMINDER TUGAS – TENGGAT HARI INI', $byTitle('Hari ini'));
        $this->assertStringStartsWith('REMINDER TUGAS – TENGGAT BESOK', $byTitle('Besok'));
        $this->assertNull($byTitle('Lusa'));
        $this->assertNull($byTitle('Menunggu'));
        $this->assertNull($byTitle('Tanpa alert'));
        $this->assertNull($byTitle('Selesai'));
    }

    // ---- Notifikasi langsung ----

    public function test_approve_notifies_assignee_not_actor_even_when_alert_type_none(): void
    {
        $task = $this->task(['status' => 'waiting_approval'], [$this->budi]);

        $this->actingAs($this->creator)->postJson(route('task-planner.approve', $task->id))->assertOk();

        $sent = $this->sent();
        $this->assertCount(1, $sent);
        $this->assertSame('6281100000002', $sent[0]['to']);
        $this->assertStringStartsWith('TUGAS DISETUJUI', $sent[0]['message']);
        $this->assertStringContainsString('disetujui oleh Anisah', $sent[0]['message']);
    }

    public function test_creator_marking_done_notifies_assignees(): void
    {
        $task = $this->task(['status' => 'in_progress'], [$this->budi, $this->wira]);

        $this->actingAs($this->creator)->postJson(route('task-planner.transition', $task->id), ['status' => 'done'])->assertOk();

        $sent = collect($this->sent());
        $this->assertEqualsCanonicalizing(['6281100000002', '6281100000003'], $sent->pluck('to')->all());
        $this->assertStringStartsWith('TUGAS SELESAI', $sent[0]['message']);
    }

    public function test_reject_notifies_assignee_and_reopen_quote_sends_nothing(): void
    {
        $task = $this->task(['status' => 'waiting_approval'], [$this->budi]);

        // Alasan wajib.
        $this->actingAs($this->creator)->postJson(route('task-planner.reject', $task->id))->assertStatus(422);
        $this->assertSame('waiting_approval', $task->fresh()->status);

        $this->actingAs($this->creator)->postJson(route('task-planner.reject', $task->id), ['reason' => 'Foto lokasi belum ada'])->assertOk();

        $this->assertSame('in_progress', $task->fresh()->status);
        $this->assertSame('↩️ Task ditolak: Foto lokasi belum ada', $task->activities()->latest('id')->value('content'));
        $sent = $this->sent();
        $this->assertCount(1, $sent);
        $this->assertSame('6281100000002', $sent[0]['to']);
        $this->assertStringStartsWith('TUGAS DITOLAK', $sent[0]['message']);
        $this->assertStringContainsString('Alasan: Foto lokasi belum ada', $sent[0]['message']);

        // Buka kembali task Quote (Done -> In Progress): bukan reject.
        $quote = $this->task(['status' => 'done', 'category_id' => TaskCategory::create(['name' => 'Quote'])->id], [$this->budi]);
        $this->actingAs($this->creator)->postJson(route('task-planner.open', $quote->id), ['reason' => 'Revisi harga'])->assertOk();
        $this->assertCount(1, $this->sent());
    }

    public function test_non_creator_cannot_reject_through_edit_form(): void
    {
        $task = $this->task(['status' => 'waiting_approval'], [$this->budi]);

        // Assignee (bukan pembuat) boleh membuka form edit, tapi tidak bisa menolak lewat status.
        $this->actingAs($this->budi)->get(route('task-planner.edit', $task->id))->assertOk()
            ->assertViewHas('statuses', ['waiting_approval', 'done']);
        $this->actingAs($this->budi)->putJson(route('task-planner.update', $task->id), $this->editPayload($task, ['status' => 'in_progress']))
            ->assertStatus(422);
        // User di luar cakupan (bukan pembuat / assignee / atasan satu divisi) dialihkan.
        $this->actingAs($this->wira)->get(route('task-planner.edit', $task->id))->assertRedirect(route('task-planner.index'));

        $this->assertSame('waiting_approval', $task->fresh()->status);
        $this->assertSame([], $this->sent());
    }

    public function test_waiting_approval_cannot_be_chosen_manually_and_visit_finishes_only_by_complete(): void
    {
        $task = $this->task(['status' => 'in_progress'], [$this->budi]);

        $this->actingAs($this->creator)->get(route('task-planner.edit', $task->id))->assertOk()
            ->assertViewHas('statuses', ['todo', 'in_progress', 'done']);
        $this->actingAs($this->creator)->putJson(route('task-planner.update', $task->id), $this->editPayload($task, ['status' => 'waiting_approval']))
            ->assertStatus(422);

        // Visit: tanpa Done / Waiting Approval di Edit maupun transition.
        $visitCategory = TaskCategory::create(['name' => 'Meeting', 'visit' => true]);
        $visit = $this->task(['status' => 'in_progress', 'category_id' => $visitCategory->id], [$this->budi]);
        $this->actingAs($this->creator)->get(route('task-planner.edit', $visit->id))->assertOk()
            ->assertViewHas('statuses', ['todo', 'in_progress']);
        $this->actingAs($this->creator)->putJson(route('task-planner.update', $visit->id), $this->editPayload($visit, ['status' => 'done']))
            ->assertStatus(422);
        $this->actingAs($this->budi)->postJson(route('task-planner.transition', $visit->id), ['status' => 'done'])
            ->assertStatus(422);
        $this->assertSame('in_progress', $visit->fresh()->status);

        // Data lama: Visit yang terlanjur Waiting Approval tidak menampilkan Approve/Reject, cukup Complete Task.
        $visit->update(['status' => 'waiting_approval']);
        $this->actingAs($this->creator)->get(route('task-planner.show', $visit->id))->assertOk()
            ->assertDontSee('class="btn btn-sm btn-accent btn-reject-task"', false)
            ->assertSee('class="btn btn-sm btn-accent btn-complete-task"', false);
        $this->assertSame(1, substr_count($this->actingAs($this->creator)->get(route('task-planner.show', $visit->id))->getContent(), 'class="btn btn-sm btn-accent btn-complete-task"'));
        $this->assertSame(['waiting_approval'], TaskPlannerControllerStatuses::editableStatuses($visit->fresh(), $this->budi->id));
    }

    public function test_cancel_sends_reason_to_assignees(): void
    {
        $task = $this->task([], [$this->budi]);

        $this->actingAs($this->creator)->postJson(route('task-planner.cancel', $task->id), ['cancel_reason' => 'Customer batal order'])->assertOk();

        $sent = $this->sent();
        $this->assertCount(1, $sent);
        $this->assertSame('6281100000002', $sent[0]['to']);
        $this->assertStringStartsWith('TUGAS DIBATALKAN', $sent[0]['message']);
        $this->assertStringContainsString('Alasan: Customer batal order', $sent[0]['message']);
    }

    private function editPayload(Task $task, array $over = []): array
    {
        return $over + [
            'title' => $task->title, 'category_id' => $task->category_id,
            'due_date' => $task->due_date->toDateString(), 'status' => $task->status,
            'assignees' => $task->assignees->pluck('id')->all(),
            'alert_type' => $task->alert_type, 'alert_target' => $task->alert_target,
        ];
    }

    public function test_due_change_goes_to_old_assignees_only_and_removed_assignee_gets_nothing(): void
    {
        $task = $this->task([], [$this->budi]);
        $nisa = $this->user('nisa', 'Nisa', '081100000004');

        // Tenggat diubah + Wira ditambah: Budi dapat perubahan tenggat, Wira hanya pesan tugas baru.
        $this->actingAs($this->creator)->putJson(route('task-planner.update', $task->id), $this->editPayload($task, [
            'due_date' => '2026-12-10', 'time' => '13:30', 'assignees' => [$this->budi->id, $this->wira->id],
        ]))->assertOk();

        $sent = collect($this->sent());
        $this->assertCount(2, $sent);
        $due = $sent->firstWhere('to', '6281100000002');
        $this->assertStringStartsWith('PERUBAHAN TENGGAT TUGAS', $due['message']);
        $this->assertStringContainsString('Tenggat lama: 05 Dec 2026', $due['message']);
        $this->assertStringContainsString('Tenggat baru: 10 Dec 2026 13:30', $due['message']);
        $this->assertStringStartsWith('INFORMASI TUGAS BARU', $sent->firstWhere('to', '6281100000003')['message']);

        // Edit ke Done sambil mengganti tenggat & menghapus Budi: hanya pesan selesai ke assignee terbaru.
        Http::fake();
        $task->refresh();
        $this->actingAs($this->creator)->putJson(route('task-planner.update', $task->id), $this->editPayload($task, [
            'due_date' => '2026-12-12', 'status' => 'done', 'assignees' => [$this->wira->id, $nisa->id],
        ]))->assertOk();

        $sent = collect($this->sent());
        $this->assertNull($sent->firstWhere('to', '6281100000002'));
        $this->assertTrue($sent->every(fn ($m) => ! str_starts_with($m['message'], 'PERUBAHAN TENGGAT')));
        $this->assertStringStartsWith('TUGAS SELESAI', $sent->firstWhere('to', '6281100000003')['message']);
    }

    public function test_mention_links_to_the_comment_and_skips_self(): void
    {
        $task = $this->task([], [$this->budi]);

        $this->actingAs($this->budi)->postJson(route('task-planner.store-activity', $task->id), [
            'content' => '@wira tolong cek ukuran pipa, @budi catat',
        ])->assertOk();

        $activityId = $task->activities()->latest('id')->value('id');
        $sent = $this->sent();
        $this->assertCount(1, $sent);
        $this->assertSame('6281100000003', $sent[0]['to']);
        $this->assertStringStartsWith('ANDA DISEBUT DALAM DISKUSI TUGAS', $sent[0]['message']);
        $this->assertStringContainsString('Budi menyebut Anda', $sent[0]['message']);
        $this->assertStringContainsString('"@wira tolong cek ukuran pipa, @budi catat"', $sent[0]['message']);
        $this->assertStringContainsString($task->whatsappUrl().'?activity='.$activityId.'#activity-'.$activityId, $sent[0]['message']);
    }

    public function test_handling_group_receives_events_and_missing_group_id_falls_back_to_personal(): void
    {
        $group = HandlingGroup::create(['name' => 'Water', 'whatsapp_group_id' => '120363000000000000@g.us']);
        $task = $this->task(['handling_group_id' => $group->id], [$this->budi]);

        $this->actingAs($this->budi)->postJson(route('task-planner.store-activity', $task->id), ['content' => 'cc @wira'])->assertOk();

        $sent = $this->sent();
        $this->assertCount(1, $sent);
        $this->assertSame('120363000000000000@g.us', $sent[0]['group']);
        $this->assertStringContainsString('Budi menyebut Wira', $sent[0]['message']);

        // ID grup kosong: dialihkan ke personal.
        Http::fake();
        $group->update(['whatsapp_group_id' => null]);
        $this->actingAs($this->creator)->postJson(route('task-planner.cancel', $task->id), ['cancel_reason' => 'Dobel'])->assertOk();
        $sent = $this->sent();
        $this->assertCount(1, $sent);
        $this->assertSame('6281100000002', $sent[0]['to']);
    }
}
