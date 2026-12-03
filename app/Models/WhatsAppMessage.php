<?php

namespace App\Models;

use App\Traits\Notifiable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Satu pesan di outbox WhatsApp. Siklus status:
 * queued -> sending -> sent | queued (coba lagi) | failed | unknown | held,
 * serta cancelled (dibatalkan admin) dan expired (lewat masa berlaku).
 */
class WhatsAppMessage extends Model
{
    use Notifiable, Prunable;

    protected $table = 'whatsapp_messages';

    public const CHANNEL_PERSONAL = 'personal';

    public const CHANNEL_GROUP = 'group';

    public const PRIORITY_HIGH = 'high';

    public const PRIORITY_LOW = 'low';

    public const STATUS_QUEUED = 'queued';

    public const STATUS_SENDING = 'sending';

    public const STATUS_SENT = 'sent';

    public const STATUS_FAILED = 'failed';

    /** Timeout setelah request terkirim: belum pasti terkirim, tidak diulang otomatis. */
    public const STATUS_UNKNOWN = 'unknown';

    /** Ditahan karena pengiriman dijeda (rem). */
    public const STATUS_HELD = 'held';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_EXPIRED = 'expired';

    public const STATUS_LABELS = [
        self::STATUS_QUEUED => 'Queued',
        self::STATUS_SENDING => 'Sending',
        self::STATUS_SENT => 'Sent',
        self::STATUS_FAILED => 'Failed',
        self::STATUS_UNKNOWN => 'Needs check',
        self::STATUS_HELD => 'Held',
        self::STATUS_CANCELLED => 'Cancelled',
        self::STATUS_EXPIRED => 'Expired',
    ];

    /** Status yang boleh dikirim ulang manual. */
    public const RESENDABLE = [self::STATUS_FAILED, self::STATUS_UNKNOWN, self::STATUS_HELD, self::STATUS_CANCELLED, self::STATUS_EXPIRED];

    /** Status yang boleh dibatalkan. */
    public const CANCELLABLE = [self::STATUS_QUEUED, self::STATUS_HELD, self::STATUS_UNKNOWN, self::STATUS_FAILED];

    /** Lama riwayat disimpan (hari). */
    public const RETENTION_DAYS = 90;

    protected $fillable = [
        'channel', 'target', 'recipient_user_id', 'recipient_name', 'message', 'content_hash',
        'module', 'event', 'reference_type', 'reference_id', 'priority', 'status', 'attempts',
        'http_status', 'last_error', 'wa_message_id', 'available_at', 'expires_at', 'sending_at',
        'sent_at', 'created_by',
    ];

    protected $casts = [
        'attempts' => 'integer',
        'http_status' => 'integer',
        'available_at' => 'datetime',
        'expires_at' => 'datetime',
        'sending_at' => 'datetime',
        'sent_at' => 'datetime',
    ];

    public function recipient(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recipient_user_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function reference(): MorphTo
    {
        return $this->morphTo();
    }

    public function prunable(): Builder
    {
        return static::where('created_at', '<', now()->subDays(self::RETENTION_DAYS));
    }

    public function statusLabel(): string
    {
        return self::STATUS_LABELS[$this->status] ?? ucfirst($this->status);
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    /** Nama tujuan untuk tampilan: user / nama tersimpan / grup / nomor. */
    public function targetLabel(): string
    {
        return $this->recipient?->display_name
            ?? $this->recipient_name
            ?? ($this->channel === self::CHANNEL_GROUP ? 'Group' : $this->target);
    }
}
