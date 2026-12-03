<?php

namespace App\Services;

/**
 * Hasil satu pengiriman ke gateway waBaileys, sudah dikelompokkan supaya
 * worker antrian bisa memutuskan: selesai, coba lagi, gagal, atau jeda.
 */
final class WhatsAppResult
{
    /** Terkirim. */
    public const SENT = 'sent';

    /** 400 / nomor kosong: data salah, tidak perlu dicoba lagi. */
    public const INVALID = 'invalid';

    /** 401 / 404: API key atau sesi bot salah — konfigurasi, jeda pengiriman. */
    public const CONFIG = 'config';

    /** 403 + code 463: akun bot dibatasi WhatsApp — rem darurat. */
    public const RESTRICTED = 'restricted';

    /** 429: melebihi batas kecepatan gateway. */
    public const THROTTLED = 'throttled';

    /** 503: sesi bot sedang terputus (gateway menyambung ulang sendiri). */
    public const UNAVAILABLE = 'unavailable';

    /** Gagal tersambung ke gateway: pesan pasti belum terkirim. */
    public const CONNECTION = 'connection';

    /** 5xx lain. */
    public const SERVER = 'server';

    /** Timeout setelah request terkirim: belum pasti terkirim. */
    public const TIMEOUT = 'timeout';

    /** Gateway belum dikonfigurasi di .env. */
    public const NOT_CONFIGURED = 'not_configured';

    public function __construct(
        public readonly string $type,
        public readonly ?int $httpStatus = null,
        public readonly ?string $error = null,
        public readonly ?string $messageId = null,
    ) {}

    public function ok(): bool
    {
        return $this->type === self::SENT;
    }

    /** Request sampai ke gateway (dipakai untuk jeda antar-pesan). */
    public function reachedGateway(): bool
    {
        return $this->httpStatus !== null || $this->type === self::TIMEOUT;
    }
}
