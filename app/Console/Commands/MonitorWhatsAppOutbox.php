<?php

namespace App\Console\Commands;

use App\Models\WhatsAppMessage;
use App\Services\WhatsAppOutbox;
use App\Services\WhatsAppService;
use Carbon\Carbon;
use Illuminate\Console\Command;

/**
 * Pemantauan outbox WhatsApp (scheduler tiap 5 menit):
 * - pesan "sending" yang tertinggal (worker mati saat mengirim) -> unknown;
 * - pesan antri / ditahan yang lewat masa berlaku -> expired;
 * - antrian tidak diproses > 10 menit (worker mati) -> notif Admin;
 * - sesi bot terputus > 15 menit -> notif Admin.
 */
class MonitorWhatsAppOutbox extends Command
{
    protected $signature = 'whatsapp:monitor';

    protected $description = 'Check the WhatsApp outbox queue, worker and gateway session; alert admins when stuck';

    public const STALE_SENDING_MINUTES = 5;

    public const BACKLOG_MINUTES = 10;

    public const SESSION_DOWN_MINUTES = 15;

    public function handle(WhatsAppService $whatsapp): int
    {
        $stale = WhatsAppMessage::where('status', WhatsAppMessage::STATUS_SENDING)
            ->where('sending_at', '<', now()->subMinutes(self::STALE_SENDING_MINUTES))
            ->update([
                'status' => WhatsAppMessage::STATUS_UNKNOWN,
                'last_error' => 'The worker stopped while sending — the message may or may not have been sent.',
                'updated_at' => now(),
            ]);

        $expired = WhatsAppMessage::whereIn('status', [WhatsAppMessage::STATUS_QUEUED, WhatsAppMessage::STATUS_HELD])
            ->whereNotNull('expires_at')->where('expires_at', '<', now())
            ->update(['status' => WhatsAppMessage::STATUS_EXPIRED, 'updated_at' => now()]);

        $paused = WhatsAppOutbox::isPaused();

        $backlog = $paused ? null : WhatsAppMessage::where('status', WhatsAppMessage::STATUS_QUEUED)
            ->where(fn ($q) => $q->where(fn ($q) => $q->whereNull('available_at')->where('created_at', '<', now()->subMinutes(self::BACKLOG_MINUTES)))
                ->orWhere('available_at', '<', now()->subMinutes(self::BACKLOG_MINUTES)))
            ->orderBy('id')->first();
        if ($backlog) {
            WhatsAppOutbox::alertAdmins('whatsapp_queue_stuck', 'WhatsApp queue is not being processed',
                'Messages have been waiting more than '.self::BACKLOG_MINUTES.' minutes. Check that the queue worker (supervisor program has-erp-wa) is running.', $backlog);
        }

        $sessionNote = 'skipped';
        if ($whatsapp->isConfigured()) {
            $connected = $whatsapp->sessionConnected();
            $settings = WhatsAppOutbox::settings();
            if ($connected === true) {
                if ($settings['session_down_since']) {
                    WhatsAppOutbox::putSettings(['session_down_since' => null]);
                }
                $sessionNote = 'connected';
            } else {
                $since = $settings['session_down_since'] ?? null;
                if (! $since) {
                    WhatsAppOutbox::putSettings(['session_down_since' => now()->toDateTimeString()]);
                } elseif (Carbon::parse($since)->diffInMinutes(now()) >= self::SESSION_DOWN_MINUTES) {
                    WhatsAppOutbox::alertAdmins('whatsapp_session_down', 'WhatsApp gateway disconnected',
                        $connected === false
                            ? 'The sender number has been disconnected from the gateway since '.$since.'. Messages wait in the queue until it reconnects.'
                            : 'The WhatsApp gateway has not been reachable since '.$since.'. Messages wait in the queue until it is back.');
                }
                $sessionNote = $connected === false ? 'disconnected' : 'unreachable';
            }
        }

        $this->info("stale={$stale} expired={$expired} backlog=".($backlog ? 'yes' : 'no').' paused='.($paused ? 'yes' : 'no')." session={$sessionNote}");

        return self::SUCCESS;
    }
}
