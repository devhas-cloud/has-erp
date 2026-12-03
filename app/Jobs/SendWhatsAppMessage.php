<?php

namespace App\Jobs;

use App\Models\WhatsAppMessage;
use App\Services\WhatsAppOutbox;
use App\Services\WhatsAppResult;
use App\Services\WhatsAppService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Mengirim satu pesan outbox. Pengiriman dibuat berurutan (kunci global +
 * satu worker) dengan jeda antar-pesan agar di bawah batas gateway
 * (30 pesan/menit) dan tidak terlihat seperti robot.
 *
 * Coba ulang diatur sendiri menurut jenis kegagalan (bukan --tries bawaan):
 * 429 / gagal tersambung / 5xx dicoba lagi bertahap, 503 menunggu sesi
 * tersambung, 400 gagal, 401/404/463 menjeda seluruh pengiriman, timeout
 * setelah request terkirim ditandai "unknown" (tidak diulang supaya tidak dobel).
 */
class SendWhatsAppMessage implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const MAX_ATTEMPTS = 5;

    /** Jeda sebelum percobaan ke-2, 3, 4, 5 (detik). */
    public const BACKOFF = [60, 300, 900, 3600];

    /** Tunggu sesi bot tersambung lagi (503). */
    public const UNAVAILABLE_DELAY = 60;

    public int $tries = 1;

    public int $timeout = 60;

    public function __construct(public int $messageId) {}

    public function handle(WhatsAppService $whatsapp): void
    {
        $lock = Cache::lock('whatsapp:send', 90);

        try {
            $lock->block(20); // 20 + kirim (maks. 20) + jeda (maks. 5) < timeout 60
        } catch (LockTimeoutException) {
            // Worker lain sedang mengirim (seharusnya tidak terjadi dengan 1 worker).
            $message = WhatsAppMessage::find($this->messageId);
            if ($message && $message->status === WhatsAppMessage::STATUS_QUEUED) {
                WhatsAppOutbox::dispatch($message, 15);
            }

            return;
        }

        $retryDelay = null;
        try {
            $retryDelay = $this->process($whatsapp);
        } finally {
            $lock->release();
        }

        // Jadwal ulang di luar kunci. Driver sync (test / tanpa worker) tidak
        // mengenal jeda — pesan dibiarkan "queued" agar tidak diulang beruntun.
        if ($retryDelay !== null && config('queue.default') !== 'sync') {
            $message = WhatsAppMessage::find($this->messageId);
            if ($message && $message->status === WhatsAppMessage::STATUS_QUEUED) {
                WhatsAppOutbox::dispatch($message, $retryDelay);
            }
        }
    }

    /** @return int|null jeda (detik) bila perlu dijadwalkan ulang */
    private function process(WhatsAppService $whatsapp): ?int
    {
        $message = WhatsAppMessage::find($this->messageId);

        // Sudah diproses job lain / dibatalkan / dikirim ulang dengan jadwal baru.
        if (! $message || $message->status !== WhatsAppMessage::STATUS_QUEUED) {
            return null;
        }
        if ($message->available_at && $message->available_at->gt(now()->addSeconds(5))) {
            return null;
        }

        if ($message->isExpired()) {
            $message->update(['status' => WhatsAppMessage::STATUS_EXPIRED]);

            return null;
        }

        if (WhatsAppOutbox::isPaused()) {
            $message->update(['status' => WhatsAppMessage::STATUS_HELD]);

            return null;
        }

        $message->update([
            'status' => WhatsAppMessage::STATUS_SENDING,
            'sending_at' => now(),
            'attempts' => $message->attempts + 1,
        ]);

        $result = $whatsapp->deliver($message->channel, $message->target, $message->message);

        $retryDelay = $this->apply($message, $result);

        if ($result->reachedGateway()) {
            $this->pause();
        }

        return $retryDelay;
    }

    private function apply(WhatsAppMessage $message, WhatsAppResult $result): ?int
    {
        $base = ['http_status' => $result->httpStatus, 'available_at' => null];

        switch ($result->type) {
            case WhatsAppResult::SENT:
                $message->update($base + [
                    'status' => WhatsAppMessage::STATUS_SENT,
                    'sent_at' => now(),
                    'wa_message_id' => $result->messageId,
                    'last_error' => null,
                ]);

                return null;

            case WhatsAppResult::TIMEOUT:
                $message->update($base + [
                    'status' => WhatsAppMessage::STATUS_UNKNOWN,
                    'last_error' => 'No answer from the gateway in time — the message may or may not have been sent. Check with the recipient before resending. ('.$result->error.')',
                ]);

                return null;

            case WhatsAppResult::RESTRICTED:
            case WhatsAppResult::CONFIG:
            case WhatsAppResult::NOT_CONFIGURED:
                $message->update($base + ['status' => WhatsAppMessage::STATUS_HELD, 'attempts' => max(0, $message->attempts - 1), 'last_error' => $result->error]);
                WhatsAppOutbox::pause(match ($result->type) {
                    WhatsAppResult::RESTRICTED => 'The bot number is restricted by WhatsApp (error 463).',
                    WhatsAppResult::NOT_CONFIGURED => 'The WhatsApp gateway is not configured on the server.',
                    default => 'The gateway rejected the API key or sender session (HTTP '.$result->httpStatus.').',
                }, null, $message);

                return null;

            case WhatsAppResult::UNAVAILABLE:
                // Sesi bot sedang tersambung ulang: tidak menghabiskan jatah coba ulang.
                $message->update($base + ['status' => WhatsAppMessage::STATUS_QUEUED, 'attempts' => max(0, $message->attempts - 1), 'last_error' => $result->error ?: 'Sender session is not connected.']);

                return self::UNAVAILABLE_DELAY;

            case WhatsAppResult::THROTTLED:
            case WhatsAppResult::CONNECTION:
            case WhatsAppResult::SERVER:
                if ($message->attempts < self::MAX_ATTEMPTS) {
                    $message->update($base + ['status' => WhatsAppMessage::STATUS_QUEUED, 'last_error' => $result->error]);

                    return self::BACKOFF[min($message->attempts, count(self::BACKOFF)) - 1];
                }
                $message->update($base + ['status' => WhatsAppMessage::STATUS_FAILED, 'last_error' => $result->error]);

                return null;

            default: // INVALID
                $message->update($base + ['status' => WhatsAppMessage::STATUS_FAILED, 'last_error' => $result->error]);

                return null;
        }
    }

    /** Jeda antar-pesan: dasar + acak, dilewati saat test. */
    private function pause(): void
    {
        if (app()->runningUnitTests() || config('queue.default') === 'sync') {
            return;
        }

        $gap = (int) config('services.wabaileys.gap_seconds', 3);
        $jitter = (int) config('services.wabaileys.gap_jitter_seconds', 2);
        sleep(max(1, $gap + ($jitter > 0 ? random_int(0, $jitter) : 0)));
    }

    public function failed(\Throwable $e): void
    {
        Log::error('SendWhatsAppMessage gagal', ['message_id' => $this->messageId, 'error' => $e->getMessage()]);

        WhatsAppMessage::whereKey($this->messageId)
            ->whereIn('status', [WhatsAppMessage::STATUS_QUEUED, WhatsAppMessage::STATUS_SENDING])
            ->update(['status' => WhatsAppMessage::STATUS_FAILED, 'last_error' => mb_substr($e->getMessage(), 0, 1000), 'updated_at' => now()]);
    }
}
