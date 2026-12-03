<?php

namespace App\Services;

use App\Models\WhatsAppMessage;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Klien untuk gateway WhatsApp waBaileys (https://github.com/abakarbit/waBaileys).
 *
 * Dibuat generik dan berdiri sendiri (bukan cuma untuk satu use-case) supaya
 * mudah dipakai di kasus-kasus lain: cukup panggil sendText()/sendToGroup()
 * dari mana saja. Service ini murni transport — penyusunan isi pesan jadi
 * tanggung jawab pemanggil, bukan service ini.
 */
class WhatsAppService
{
    private string $baseUrl;

    private string $apiKey;

    private string $senderPhone;

    public function __construct()
    {
        $this->baseUrl = rtrim(config('services.wabaileys.url') ?? '', '/');
        $this->apiKey = config('services.wabaileys.api_key') ?? '';
        $this->senderPhone = config('services.wabaileys.sender_phone') ?? '';
    }

    public function isConfigured(): bool
    {
        return $this->baseUrl !== '' && $this->apiKey !== '' && $this->senderPhone !== '';
    }

    /**
     * Normalisasi nomor ke format waBaileys: kode negara tanpa "+", 8-15 digit.
     */
    public function formatNumber(string $number): string
    {
        $number = preg_replace('/\D+/', '', trim($number));

        if ($number === '') {
            return '';
        }

        if (str_starts_with($number, '0')) {
            $number = '62'.substr($number, 1);
        } elseif (str_starts_with($number, '8')) {
            $number = '62'.$number;
        }

        return $number;
    }

    /**
     * Kirim pesan teks personal ke satu nomor (langsung, tanpa antrian).
     * Notifikasi aplikasi memakai WhatsAppOutbox; ini hanya transport.
     */
    public function sendText(string $to, string $message): bool
    {
        return $this->deliver(WhatsAppMessage::CHANNEL_PERSONAL, $to, $message)->ok();
    }

    /**
     * Kirim pesan teks ke grup WhatsApp. $groupJid formatnya "xxxx-xxxx@g.us".
     */
    public function sendToGroup(string $groupJid, string $message): bool
    {
        return $this->deliver(WhatsAppMessage::CHANNEL_GROUP, $groupJid, $message)->ok();
    }

    /**
     * Kirim satu pesan dan kembalikan hasil yang sudah dikelompokkan
     * (lihat WhatsAppResult) — dipakai worker antrian.
     */
    public function deliver(string $channel, string $target, string $message): WhatsAppResult
    {
        if (! $this->isConfigured()) {
            Log::warning('waBaileys not configured — skipping send', ['target' => $target]);

            return new WhatsAppResult(WhatsAppResult::NOT_CONFIGURED, null, 'WhatsApp gateway is not configured.');
        }

        if ($channel === WhatsAppMessage::CHANNEL_GROUP) {
            $target = trim($target);
            $path = '/api/send-group';
            $payload = ['phone' => $this->senderPhone, 'groupJid' => $target, 'message' => $message];
        } else {
            $target = $this->formatNumber($target);
            $path = '/api/send';
            $payload = ['phone' => $this->senderPhone, 'to' => $target, 'message' => $message];
        }

        if ($target === '') {
            Log::warning('waBaileys: tujuan kosong setelah normalisasi — skip');

            return new WhatsAppResult(WhatsAppResult::INVALID, null, 'Empty recipient number.');
        }

        return $this->post($path, $payload, $target);
    }

    /**
     * Status sesi nomor pengirim: true = terhubung, false = terputus /
     * belum dipasangkan, null = gateway tidak bisa dihubungi / belum dikonfigurasi.
     */
    public function sessionConnected(): ?bool
    {
        if (! $this->isConfigured()) {
            return null;
        }

        try {
            $response = Http::withHeaders(['X-API-Key' => $this->apiKey])
                ->connectTimeout(5)->timeout(10)
                ->get($this->baseUrl.'/api/sessions');
        } catch (\Throwable $e) {
            return null;
        }

        if (! $response->successful()) {
            return null;
        }

        $session = collect($response->json('sessions', []))
            ->first(fn ($s) => $this->formatNumber((string) ($s['phone'] ?? '')) === $this->formatNumber($this->senderPhone));

        return (bool) ($session['connected'] ?? false);
    }

    private function post(string $path, array $payload, string $target): WhatsAppResult
    {
        try {
            $response = Http::withHeaders([
                'X-API-Key' => $this->apiKey,
                'Content-Type' => 'application/json',
            ])->connectTimeout(5)->timeout(15)->post($this->baseUrl.$path, $payload);
        } catch (ConnectionException $e) {
            // Gagal tersambung (pesan pasti belum terkirim) vs timeout saat
            // menunggu jawaban (bisa jadi sudah terkirim).
            $msg = $e->getMessage();
            $notSent = preg_match('/Failed to connect|Could not resolve|Connection refused|Connection timed out|Resolving timed out|cURL error (6|7)\b/i', $msg);
            Log::warning('waBaileys connection problem', ['target' => $target, 'message' => $msg]);

            return new WhatsAppResult($notSent ? WhatsAppResult::CONNECTION : WhatsAppResult::TIMEOUT, null, $msg);
        } catch (\Throwable $e) {
            Log::error('waBaileys service exception', ['target' => $target, 'message' => $e->getMessage()]);

            return new WhatsAppResult(WhatsAppResult::CONNECTION, null, $e->getMessage());
        }

        $status = $response->status();

        if ($response->successful()) {
            $id = $response->json('id');
            Log::info('waBaileys send success', ['target' => $target, 'message_id' => $id]);

            return new WhatsAppResult(WhatsAppResult::SENT, $status, null, $id ? (string) $id : null);
        }

        $body = $response->json();
        $error = is_array($body) ? (string) ($body['error'] ?? $body['message'] ?? '') : '';
        $error = $error !== '' ? $error : mb_substr($response->body(), 0, 500);

        // Kontrak error waBaileys: 403 + code 463 = akun bot dibatasi WhatsApp,
        // butuh campur tangan manusia — beda perlakuan dari kegagalan biasa.
        if ($status === 403 && (int) (is_array($body) ? ($body['code'] ?? 0) : 0) === 463) {
            Log::critical('waBaileys: akun bot dibatasi WhatsApp — hentikan pengiriman', ['target' => $target]);

            return new WhatsAppResult(WhatsAppResult::RESTRICTED, $status, $error ?: 'Account restricted by WhatsApp (463).');
        }

        Log::warning('waBaileys send failed', ['target' => $target, 'status' => $status, 'body' => mb_substr($response->body(), 0, 500)]);

        $type = match (true) {
            $status === 429 => WhatsAppResult::THROTTLED,
            $status === 503 => WhatsAppResult::UNAVAILABLE,
            in_array($status, [401, 404], true) => WhatsAppResult::CONFIG,
            $status >= 500 => WhatsAppResult::SERVER,
            default => WhatsAppResult::INVALID,
        };

        return new WhatsAppResult($type, $status, $error);
    }
}
