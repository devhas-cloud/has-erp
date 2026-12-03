<?php

namespace App\Services;

use App\Jobs\SendWhatsAppMessage;
use App\Models\AppSetting;
use App\Models\Notification;
use App\Models\User;
use App\Models\WhatsAppMessage;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

/**
 * Pintu tunggal pengiriman WhatsApp aplikasi. Pesan dicatat di outbox
 * (whatsapp_messages) — ikut transaksi aksi pemanggil — lalu job pengirim
 * di-dispatch setelah commit. Worker mengirim berurutan dengan jeda.
 *
 * Juga menyimpan "rem" pengiriman (pause/resume) di AppSetting.
 */
class WhatsAppOutbox
{
    public const SETTING_KEY = 'whatsapp.outbox';

    public const DEFAULTS = [
        'paused' => false,
        'paused_reason' => null,
        'paused_at' => null,
        'paused_by' => null,
        'session_down_since' => null,
        'alerts' => [],
    ];

    /**
     * Pesan identik ke tujuan sama dalam rentang ini dianggap dobel (klik ganda,
     * request terulang). Sengaja pendek: kejadian sah yang berulang (selesai ->
     * dibuka -> selesai) tetap terkirim.
     */
    public const DEDUPE_SECONDS = 60;

    /** Masa berlaku notifikasi langsung yang belum terkirim. */
    public const DIRECT_TTL_HOURS = 24;

    public function __construct(private WhatsAppService $whatsapp) {}

    public function isConfigured(): bool
    {
        return $this->whatsapp->isConfigured();
    }

    /** Ke nomor WhatsApp user (dilewati bila user / nomornya kosong). */
    public function toUser(?User $user, string $message, string $module, string $event, ?Model $reference = null,
        string $priority = WhatsAppMessage::PRIORITY_HIGH, ?CarbonInterface $expiresAt = null): ?WhatsAppMessage
    {
        if (! $user || blank($user->phone_number)) {
            return null;
        }

        return $this->toNumber($user->phone_number, $message, $module, $event, $reference, $user, null, $priority, $expiresAt);
    }

    /** Ke nomor bebas (mis. peminjam dari luar). */
    public function toNumber(?string $phone, string $message, string $module, string $event, ?Model $reference = null,
        ?User $user = null, ?string $name = null, string $priority = WhatsAppMessage::PRIORITY_HIGH,
        ?CarbonInterface $expiresAt = null): ?WhatsAppMessage
    {
        $target = $this->whatsapp->formatNumber((string) $phone);
        if ($target === '') {
            return null;
        }

        return $this->queue(WhatsAppMessage::CHANNEL_PERSONAL, $target, $message, $module, $event, $reference, $user, $name, $priority, $expiresAt);
    }

    /** Ke grup WhatsApp (JID "xxxx@g.us"). */
    public function toGroup(?string $groupJid, string $message, string $module, string $event, ?Model $reference = null,
        ?string $name = null, string $priority = WhatsAppMessage::PRIORITY_HIGH, ?CarbonInterface $expiresAt = null): ?WhatsAppMessage
    {
        $target = trim((string) $groupJid);
        if ($target === '') {
            return null;
        }

        return $this->queue(WhatsAppMessage::CHANNEL_GROUP, $target, $message, $module, $event, $reference, null, $name, $priority, $expiresAt);
    }

    private function queue(string $channel, string $target, string $message, string $module, string $event, ?Model $reference,
        ?User $user, ?string $name, string $priority, ?CarbonInterface $expiresAt): ?WhatsAppMessage
    {
        if (! $this->whatsapp->isConfigured()) {
            Log::warning('waBaileys not configured — pesan tidak diantrikan', ['module' => $module, 'event' => $event]);

            return null;
        }

        $hash = sha1($message);
        $duplicate = WhatsAppMessage::where('target', $target)
            ->where('content_hash', $hash)
            ->where('created_at', '>=', now()->subSeconds(self::DEDUPE_SECONDS))
            ->whereNotIn('status', [WhatsAppMessage::STATUS_FAILED, WhatsAppMessage::STATUS_CANCELLED, WhatsAppMessage::STATUS_EXPIRED])
            ->first();
        if ($duplicate) {
            return $duplicate;
        }

        $paused = self::isPaused();
        $row = WhatsAppMessage::create([
            'channel' => $channel,
            'target' => $target,
            'recipient_user_id' => $user?->id,
            'recipient_name' => $name ? mb_substr($name, 0, 150) : null,
            'message' => $message,
            'content_hash' => $hash,
            'module' => $module,
            'event' => $event,
            'reference_type' => $reference?->getMorphClass(),
            'reference_id' => $reference?->getKey(),
            'priority' => $priority === WhatsAppMessage::PRIORITY_LOW ? WhatsAppMessage::PRIORITY_LOW : WhatsAppMessage::PRIORITY_HIGH,
            'status' => $paused ? WhatsAppMessage::STATUS_HELD : WhatsAppMessage::STATUS_QUEUED,
            'expires_at' => $expiresAt ?? now()->addHours(self::DIRECT_TTL_HOURS),
            'created_by' => Auth::id(),
        ]);

        if (! $paused) {
            self::dispatch($row);
        }

        return $row;
    }

    /**
     * Ringkas hasil antrian untuk laporan pemanggil: null = tidak diantrikan,
     * true = antri / terkirim, false = gagal / ditahan. Dengan driver sync
     * status sudah final; dengan worker biasanya masih "queued".
     */
    public static function accepted(?WhatsAppMessage $message): ?bool
    {
        if (! $message) {
            return null;
        }

        return in_array($message->fresh()?->status, [WhatsAppMessage::STATUS_QUEUED, WhatsAppMessage::STATUS_SENDING, WhatsAppMessage::STATUS_SENT], true);
    }

    /** Jadwalkan job pengirim (setelah transaksi pemanggil commit). */
    public static function dispatch(WhatsAppMessage $message, int $delaySeconds = 0): void
    {
        $message->forceFill(['available_at' => $delaySeconds > 0 ? now()->addSeconds($delaySeconds) : null])->saveQuietly();

        $pending = SendWhatsAppMessage::dispatch($message->id)
            ->onQueue(self::queueName($message->priority))
            ->afterCommit();

        if ($delaySeconds > 0) {
            $pending->delay($delaySeconds);
        }
    }

    public static function queueName(string $priority): string
    {
        return $priority === WhatsAppMessage::PRIORITY_LOW
            ? (string) config('services.wabaileys.queue_low', 'wa-low')
            : (string) config('services.wabaileys.queue_high', 'wa-high');
    }

    // ---- Rem pengiriman ----

    public static function settings(): array
    {
        return array_merge(self::DEFAULTS, AppSetting::get(self::SETTING_KEY, self::DEFAULTS));
    }

    public static function putSettings(array $changes): void
    {
        AppSetting::put(self::SETTING_KEY, array_merge(self::settings(), $changes));
    }

    public static function isPaused(): bool
    {
        return (bool) self::settings()['paused'];
    }

    /**
     * Hentikan semua pengiriman (otomatis saat bot dibatasi / konfigurasi salah,
     * atau manual oleh admin). Pesan antri berikutnya menjadi "held".
     */
    public static function pause(string $reason, ?User $by = null, ?WhatsAppMessage $trigger = null): void
    {
        if (self::isPaused()) {
            return;
        }

        self::putSettings([
            'paused' => true,
            'paused_reason' => $reason,
            'paused_at' => now()->toDateTimeString(),
            'paused_by' => $by?->display_name,
        ]);

        Log::critical('WhatsApp outbox dijeda', ['reason' => $reason, 'by' => $by?->id]);

        if (! $by) {
            self::alertAdmins('whatsapp_paused', 'WhatsApp sending paused',
                $reason.' All WhatsApp messages are held until an admin resumes sending.', $trigger, force: true);
        }
    }

    /** Lanjutkan pengiriman; pesan "held" yang belum kedaluwarsa diantrikan lagi. */
    public static function resume(?User $by = null): int
    {
        self::putSettings(['paused' => false, 'paused_reason' => null, 'paused_at' => null, 'paused_by' => null]);

        WhatsAppMessage::where('status', WhatsAppMessage::STATUS_HELD)
            ->whereNotNull('expires_at')->where('expires_at', '<', now())
            ->update(['status' => WhatsAppMessage::STATUS_EXPIRED, 'updated_at' => now()]);

        $count = 0;
        WhatsAppMessage::where('status', WhatsAppMessage::STATUS_HELD)->orderBy('id')
            ->each(function (WhatsAppMessage $m) use (&$count) {
                $m->update(['status' => WhatsAppMessage::STATUS_QUEUED]);
                self::dispatch($m);
                $count++;
            });

        Log::info('WhatsApp outbox dilanjutkan', ['by' => $by?->id, 'requeued' => $count]);

        return $count;
    }

    /** Kirim ulang manual: status kembali antri dengan masa berlaku baru. */
    public static function resend(WhatsAppMessage $message): void
    {
        $message->update([
            'status' => self::isPaused() ? WhatsAppMessage::STATUS_HELD : WhatsAppMessage::STATUS_QUEUED,
            'attempts' => 0,
            'expires_at' => now()->addHours(self::DIRECT_TTL_HOURS),
            'sending_at' => null,
        ]);

        if ($message->status === WhatsAppMessage::STATUS_QUEUED) {
            self::dispatch($message);
        }
    }

    /**
     * Notifikasi aplikasi ke semua Admin. Kejadian sejenis dibatasi sekali per
     * jam supaya tidak membanjiri lonceng notifikasi (kecuali $force).
     */
    public static function alertAdmins(string $type, string $title, string $body, ?WhatsAppMessage $about = null, bool $force = false): void
    {
        $settings = self::settings();
        $last = $settings['alerts'][$type] ?? null;
        if (! $force && $last && Carbon::parse($last)->diffInMinutes(now()) < 60) {
            return;
        }
        self::putSettings(['alerts' => array_merge($settings['alerts'] ?? [], [$type => now()->toDateTimeString()])]);

        $url = route('whatsapp-outbox.index');
        foreach (User::where('role', 'Admin')->get() as $admin) {
            Notification::create([
                'user_id' => $admin->id,
                'type' => $type,
                'title' => $title,
                'body' => $body,
                'notifiable_type' => WhatsAppMessage::class,
                'notifiable_id' => $about?->id ?? 0,
                'data' => ['url' => $url, 'group_title' => 'WhatsApp Outbox'],
            ]);
        }
    }
}
