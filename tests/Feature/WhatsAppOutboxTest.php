<?php

namespace Tests\Feature;

use App\Jobs\SendWhatsAppMessage;
use App\Models\Module;
use App\Models\Notification;
use App\Models\User;
use App\Models\WhatsAppMessage;
use App\Services\WhatsAppOutbox;
use App\Services\WhatsAppService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Outbox WhatsApp: antrian, penanganan per jenis error, rem, kedaluwarsa,
 * pemantauan, dan halaman WhatsApp Outbox.
 */
class WhatsAppOutboxTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.wabaileys.url' => 'https://wa.test',
            'services.wabaileys.api_key' => 'key',
            'services.wabaileys.sender_phone' => '628111',
        ]);

        Module::create(['module_code' => 'MOD_WHATSAPP_OUTBOX', 'module_name' => 'WhatsApp Outbox', 'route_name' => 'whatsapp-outbox', 'icon' => 'x', 'group' => 'Master Data']);

        $this->admin = User::create(['username' => 'admin', 'full_name' => 'Admin', 'email' => 'admin@has.com', 'password' => bcrypt('x'), 'role' => 'Admin', 'phone_number' => '081200000001']);
        $this->staff = User::create(['username' => 'staff', 'full_name' => 'Staff', 'email' => 'staff@has.com', 'password' => bcrypt('x'), 'role' => 'User', 'phone_number' => '081200000002']);
    }

    /** Fake gateway dengan respons yang bisa diganti di tengah test (Http::fake berulang menumpuk). */
    private \Closure $gateway;

    private function fakeGateway(\Closure $respond): void
    {
        $this->gateway = $respond;
        Http::fake(fn ($request) => ($this->gateway)($request));
    }

    private function outbox(): WhatsAppOutbox
    {
        return app(WhatsAppOutbox::class);
    }

    private function queueStaff(string $text = 'Halo'): ?WhatsAppMessage
    {
        return $this->outbox()->toUser($this->staff, $text, 'task', 'new_task');
    }

    public function test_message_is_recorded_and_sent_with_message_id(): void
    {
        Http::fake(['wa.test/*' => Http::response(['success' => true, 'id' => 'WAID1'], 200)]);

        $row = $this->queueStaff('Tugas baru')->fresh();

        $this->assertSame(WhatsAppMessage::STATUS_SENT, $row->status);
        $this->assertSame('WAID1', $row->wa_message_id);
        $this->assertSame('6281200000002', $row->target);
        $this->assertSame($this->staff->id, $row->recipient_user_id);
        $this->assertSame(1, $row->attempts);
        $this->assertNotNull($row->expires_at);
        Http::assertSent(fn ($r) => $r->url() === 'https://wa.test/api/send' && $r['to'] === '6281200000002' && $r['message'] === 'Tugas baru');
    }

    public function test_nothing_is_queued_when_gateway_not_configured_or_number_empty(): void
    {
        Http::fake();
        config(['services.wabaileys.url' => '']);
        $this->assertNull($this->queueStaff());

        config(['services.wabaileys.url' => 'https://wa.test']);
        $this->staff->update(['phone_number' => null]);
        $this->assertNull($this->queueStaff());

        $this->assertSame(0, WhatsAppMessage::count());
        Http::assertNothingSent();
    }

    public function test_identical_message_within_a_minute_is_not_sent_twice(): void
    {
        Http::fake(['wa.test/*' => Http::response(['id' => 'X'], 200)]);

        $first = $this->queueStaff('Sama');
        $second = $this->queueStaff('Sama');
        $this->assertSame($first->id, $second->id);
        Http::assertSentCount(1);

        $this->travel(2)->minutes();
        $this->queueStaff('Sama');
        Http::assertSentCount(2);
        $this->assertSame(2, WhatsAppMessage::count());
    }

    public function test_message_inside_rolled_back_transaction_is_discarded(): void
    {
        Http::fake();

        try {
            DB::transaction(function () {
                $this->queueStaff('Batal');
                throw new \RuntimeException('gagal simpan');
            });
        } catch (\RuntimeException) {
        }

        $this->assertSame(0, WhatsAppMessage::count());
        Http::assertNothingSent();
    }

    public function test_bad_request_fails_without_retry(): void
    {
        Http::fake(['wa.test/*' => Http::response(['success' => false, 'error' => 'invalid number'], 400)]);

        $row = $this->queueStaff()->fresh();

        $this->assertSame(WhatsAppMessage::STATUS_FAILED, $row->status);
        $this->assertSame(400, $row->http_status);
        $this->assertSame('invalid number', $row->last_error);
        Http::assertSentCount(1);
    }

    public function test_temporary_failure_is_rescheduled_with_backoff(): void
    {
        config(['queue.default' => 'database']);
        Queue::fake();
        Http::fake(['wa.test/*' => Http::response(['error' => 'rate limited'], 429)]);

        $row = $this->queueStaff();
        Queue::assertPushedOn('wa-high', SendWhatsAppMessage::class);

        (new SendWhatsAppMessage($row->id))->handle(app(WhatsAppService::class));

        $row->refresh();
        $this->assertSame(WhatsAppMessage::STATUS_QUEUED, $row->status);
        $this->assertSame(1, $row->attempts);
        $this->assertTrue($row->available_at->between(now()->addSeconds(55), now()->addSeconds(65)));
        Queue::assertPushed(SendWhatsAppMessage::class, fn ($job) => $job->messageId === $row->id && $job->delay === SendWhatsAppMessage::BACKOFF[0]);

        // Percobaan terakhir gagal -> failed.
        $row->update(['attempts' => SendWhatsAppMessage::MAX_ATTEMPTS - 1, 'available_at' => null]);
        (new SendWhatsAppMessage($row->id))->handle(app(WhatsAppService::class));
        $this->assertSame(WhatsAppMessage::STATUS_FAILED, $row->fresh()->status);
    }

    public function test_low_priority_messages_use_low_queue(): void
    {
        config(['queue.default' => 'database']);
        Queue::fake();

        $this->outbox()->toGroup('123-456@g.us', 'Ringkasan', 'finance', 'digest', priority: WhatsAppMessage::PRIORITY_LOW, expiresAt: now()->endOfDay());

        Queue::assertPushedOn('wa-low', SendWhatsAppMessage::class);
    }

    public function test_session_unavailable_does_not_use_up_attempts(): void
    {
        Http::fake(['wa.test/*' => Http::response(['error' => 'session not connected'], 503)]);

        $row = $this->queueStaff()->fresh();

        $this->assertSame(WhatsAppMessage::STATUS_QUEUED, $row->status);
        $this->assertSame(0, $row->attempts);
    }

    public function test_timeout_after_request_is_marked_unknown_but_connect_failure_is_retried(): void
    {
        $this->fakeGateway(fn () => throw new ConnectionException('cURL error 28: Operation timed out after 15001 milliseconds with 0 bytes received'));
        $timeout = $this->queueStaff('Satu')->fresh();
        $this->assertSame(WhatsAppMessage::STATUS_UNKNOWN, $timeout->status);

        $this->gateway = fn () => throw new ConnectionException('cURL error 7: Failed to connect to wa.test port 443');
        $refused = $this->queueStaff('Dua')->fresh();
        $this->assertSame(WhatsAppMessage::STATUS_QUEUED, $refused->status);
        $this->assertSame(1, $refused->attempts);
    }

    public function test_restricted_account_pauses_sending_and_alerts_admins_until_resumed(): void
    {
        $this->fakeGateway(fn () => Http::response(['success' => false, 'code' => 463], 403));

        $first = $this->queueStaff('Pertama')->fresh();
        $this->assertSame(WhatsAppMessage::STATUS_HELD, $first->status);
        $this->assertTrue(WhatsAppOutbox::isPaused());
        $this->assertSame(1, Notification::where('user_id', $this->admin->id)->where('type', 'whatsapp_paused')->count());
        $this->assertSame(0, Notification::where('user_id', $this->staff->id)->count());

        // Selama dijeda: pesan baru ditahan tanpa request ke gateway.
        $second = $this->queueStaff('Kedua');
        $this->assertSame(WhatsAppMessage::STATUS_HELD, $second->fresh()->status);
        Http::assertSentCount(1);

        // Lanjutkan: semua yang ditahan dikirim.
        $this->gateway = fn () => Http::response(['id' => 'OK'], 200);
        $this->assertSame(2, WhatsAppOutbox::resume($this->admin));
        $this->assertFalse(WhatsAppOutbox::isPaused());
        $this->assertSame(WhatsAppMessage::STATUS_SENT, $first->fresh()->status);
        $this->assertSame(WhatsAppMessage::STATUS_SENT, $second->fresh()->status);
    }

    public function test_wrong_api_key_also_pauses(): void
    {
        Http::fake(['wa.test/*' => Http::response(['error' => 'unauthorized'], 401)]);

        $this->assertSame(WhatsAppMessage::STATUS_HELD, $this->queueStaff()->fresh()->status);
        $this->assertTrue(WhatsAppOutbox::isPaused());
    }

    public function test_expired_message_is_not_sent(): void
    {
        config(['queue.default' => 'database']);
        Queue::fake();
        Http::fake();

        $row = $this->queueStaff();
        $this->travel(WhatsAppOutbox::DIRECT_TTL_HOURS + 1)->hours();
        (new SendWhatsAppMessage($row->id))->handle(app(WhatsAppService::class));

        $this->assertSame(WhatsAppMessage::STATUS_EXPIRED, $row->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_monitor_marks_stale_and_expired_messages_and_alerts_on_backlog(): void
    {
        config(['queue.default' => 'database']);
        Queue::fake();
        Http::fake(['wa.test/api/sessions' => Http::response(['sessions' => [['phone' => '628111', 'connected' => true]]], 200)]);

        $stale = $this->queueStaff('Stale');
        $stale->update(['status' => WhatsAppMessage::STATUS_SENDING, 'sending_at' => now()->subMinutes(10)]);
        $expired = $this->queueStaff('Expired');
        $expired->update(['expires_at' => now()->subMinute()]);
        $waiting = $this->queueStaff('Waiting');
        $waiting->forceFill(['created_at' => now()->subMinutes(15)])->save();

        Artisan::call('whatsapp:monitor');

        $this->assertSame(WhatsAppMessage::STATUS_UNKNOWN, $stale->fresh()->status);
        $this->assertSame(WhatsAppMessage::STATUS_EXPIRED, $expired->fresh()->status);
        $this->assertSame(1, Notification::where('user_id', $this->admin->id)->where('type', 'whatsapp_queue_stuck')->count());

        // Peringatan sejenis tidak diulang dalam satu jam.
        Artisan::call('whatsapp:monitor');
        $this->assertSame(1, Notification::where('type', 'whatsapp_queue_stuck')->count());
    }

    public function test_monitor_alerts_when_session_down_for_fifteen_minutes(): void
    {
        Http::fake(['wa.test/api/sessions' => Http::response(['sessions' => [['phone' => '628111', 'connected' => false]]], 200)]);

        Artisan::call('whatsapp:monitor');
        $this->assertSame(0, Notification::where('type', 'whatsapp_session_down')->count());

        $this->travel(16)->minutes();
        Artisan::call('whatsapp:monitor');
        $this->assertSame(1, Notification::where('user_id', $this->admin->id)->where('type', 'whatsapp_session_down')->count());
    }

    public function test_old_history_is_pruned(): void
    {
        Http::fake(['wa.test/*' => Http::response(['id' => 'X'], 200)]);
        $old = $this->queueStaff('Lama');
        $old->forceFill(['created_at' => now()->subDays(WhatsAppMessage::RETENTION_DAYS + 1)])->save();
        $new = $this->queueStaff('Baru');

        Artisan::call('model:prune', ['--model' => [WhatsAppMessage::class]]);

        $this->assertNull(WhatsAppMessage::find($old->id));
        $this->assertNotNull(WhatsAppMessage::find($new->id));
    }

    public function test_outbox_page_and_actions_for_admin(): void
    {
        $this->fakeGateway(fn ($r) => str_ends_with($r->url(), '/api/sessions')
            ? Http::response(['sessions' => []], 200)
            : Http::response(['error' => 'bad'], 400));
        $failed = $this->queueStaff('Gagal');

        $this->actingAs($this->admin)->get(route('whatsapp-outbox.index'))->assertOk()->assertSee('WhatsApp Outbox');
        $this->getJson(route('whatsapp-outbox.data', ['draw' => 1, 'status' => 'failed']))
            ->assertOk()->assertJsonPath('recordsFiltered', 1)->assertJsonPath('data.0.id', $failed->id)->assertJsonPath('status_counts.failed', 1);
        $this->getJson(route('whatsapp-outbox.status'))->assertOk()->assertJsonPath('session', false)->assertJsonPath('paused', false);
        $this->getJson(route('whatsapp-outbox.show', $failed->id))->assertOk()->assertJsonPath('message', 'Gagal');

        // Kirim ulang -> berhasil.
        $this->gateway = fn () => Http::response(['id' => 'RESENT'], 200);
        $this->postJson(route('whatsapp-outbox.resend', $failed->id))->assertOk();
        $this->assertSame(WhatsAppMessage::STATUS_SENT, $failed->fresh()->status);
        $this->postJson(route('whatsapp-outbox.resend', $failed->id))->assertStatus(422);

        // Jeda manual: tanpa notif Admin, pesan baru ditahan, bisa dibatalkan.
        $this->postJson(route('whatsapp-outbox.pause'), ['reason' => 'Ganti nomor'])->assertOk();
        $this->assertSame('Ganti nomor', WhatsAppOutbox::settings()['paused_reason']);
        $this->assertSame(0, Notification::where('type', 'whatsapp_paused')->count());
        $this->postJson(route('whatsapp-outbox.test'), ['phone' => '0812 0000 0009'])->assertOk();
        $test = WhatsAppMessage::where('module', 'outbox_test')->firstOrFail();
        $this->assertSame(WhatsAppMessage::STATUS_HELD, $test->status);
        $this->assertSame('6281200000009', $test->target);
        $this->postJson(route('whatsapp-outbox.cancel', $test->id))->assertOk();
        $this->postJson(route('whatsapp-outbox.resume'))->assertOk()->assertJsonPath('message', 'Sending resumed. 0 held message(s) queued again.');
        $this->assertSame(WhatsAppMessage::STATUS_CANCELLED, $test->fresh()->status);
    }

    public function test_outbox_page_requires_module_access(): void
    {
        $this->actingAs($this->staff)->getJson(route('whatsapp-outbox.data', ['draw' => 1]))->assertForbidden();
        $this->actingAs($this->staff)->postJson(route('whatsapp-outbox.pause'))->assertForbidden();
    }
}
