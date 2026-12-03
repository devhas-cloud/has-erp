<?php

namespace App\Models;

use App\Traits\Loggable;
use App\Traits\Notifiable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Task extends Model
{
    use Loggable;
    use Notifiable;

    public const STATUS_CANCELLED = 'cancelled';

    public const CANCELLABLE_STATUSES = ['todo', 'in_progress'];

    protected $fillable = [
        'creator_id',
        'lead_id',
        'opportunity_id',
        'project_id',
        'activity_id',
        'category_id',
        'account_contact_id',
        'handling_group_id',
        'whatsapp_group_id',
        'title',
        'description',
        'due_date',
        'time',
        'status',
        'cancel_reason',
        'cancelled_by',
        'cancelled_at',
        'requires_approval',
        'alert_type',
        'alert_target',
        'alert_time',
        'is_alert_sent',
    ];

    protected $casts = [
        'due_date' => 'date',
        'alert_time' => 'datetime',
        'cancelled_at' => 'datetime',
        'requires_approval' => 'boolean',
        'is_alert_sent' => 'boolean',
    ];

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'creator_id');
    }

    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function canBeCancelled(): bool
    {
        return in_array($this->status, self::CANCELLABLE_STATUSES, true);
    }

    public function isCancelled(): bool
    {
        return $this->status === self::STATUS_CANCELLED;
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(TaskCategory::class, 'category_id');
    }

    /**
     * Kontak yang dikunjungi — hanya relevan untuk task kategori "Visit".
     */
    public function accountContact(): BelongsTo
    {
        return $this->belongsTo(AccountContact::class);
    }

    public function handlingGroup(): BelongsTo
    {
        return $this->belongsTo(HandlingGroup::class, 'handling_group_id');
    }

    public function division(): BelongsTo
    {
        return $this->belongsTo(Division::class);
    }

    public function whatsappGroup(): BelongsTo
    {
        return $this->belongsTo(WhatsAppGroup::class);
    }

    public function assignees(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'task_assignees')
            ->withPivot('assigned_at')
            ->withTimestamps();
    }

    /**
     * Sales yang terlibat: pembuat task dulu, lalu assignee yang berada di
     * divisi Sales. Assignee non-sales diabaikan.
     */
    public function salesUsers()
    {
        $assignees = $this->assignees()
            ->with('division')
            ->get()
            ->filter(fn (User $user) => strcasecmp(trim((string) $user->division?->division_name), 'Sales') === 0)
            ->sortBy(fn (User $user) => (string) $user->pivot?->assigned_at);

        return collect([$this->creator])
            ->filter()
            ->merge($assignees)
            ->unique('id')
            ->values();
    }

    public function activities(): HasMany
    {
        return $this->hasMany(TaskActivity::class);
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    /**
     * Task milik suatu divisi: pembuat atau salah satu assignee berada di divisi itu.
     */
    public function scopeForDivision($query, string $divisionName)
    {
        $inDivision = fn ($u) => $u->whereHas('division', fn ($d) => $d->where('division_name', $divisionName));

        return $query->where(fn ($q) => $q->whereHas('creator', $inDivision)->orWhereHas('assignees', $inDivision));
    }

    /**
     * Task yang boleh dilihat user (daftar, Kanban, detail, export):
     * - global delegator (Admin / Owner / Manager) melihat semua;
     * - selain itu: task yang ia buat / ditugaskan kepadanya, ditambah task yang
     *   pembuat atau salah satu assignee-nya bawahan satu divisi (level hierarki
     *   lebih rendah = angka hierarchy_level lebih besar).
     * Rantai: Manager -> Manager Division -> Wakil Manager -> Supervisor -> Staff.
     * Hanya melihat; hak ubah / approve tetap milik pembuat.
     */
    public function scopeVisibleTo(Builder $query, ?User $user): Builder
    {
        if (! $user) {
            return $query->whereRaw('1 = 0');
        }

        $role = $user->relationLoaded('hierarchyRole') ? $user->hierarchyRole : $user->hierarchyRole()->first();
        if ($role?->is_global_delegator) {
            return $query;
        }

        return $query->where(function (Builder $q) use ($user, $role) {
            $q->where('creator_id', $user->id)
                ->orWhereHas('assignees', fn ($a) => $a->where('users.id', $user->id));

            if ($role && $user->division_id) {
                $subordinate = fn ($u) => $u->where('users.division_id', $user->division_id)
                    ->whereHas('hierarchyRole', fn ($r) => $r->where('hierarchy_level', '>', $role->hierarchy_level));

                $q->orWhereHas('creator', $subordinate)->orWhereHas('assignees', $subordinate);
            }
        });
    }

    /**
     * Orang yang task-nya bisa dipilih di filter "Person": global delegator =
     * semua user; selain itu diri sendiri + bawahan satu divisi (aturan sama
     * dengan scopeVisibleTo). Urut: diri sendiri, lalu level, lalu nama.
     *
     * @return \Illuminate\Support\Collection<int, User>
     */
    public static function peopleVisibleTo(User $user): \Illuminate\Support\Collection
    {
        $role = $user->relationLoaded('hierarchyRole') ? $user->hierarchyRole : $user->hierarchyRole()->first();
        $query = User::with('hierarchyRole');

        if (! $role?->is_global_delegator) {
            $query->where(function ($q) use ($user, $role) {
                $q->where('id', $user->id);
                if ($role && $user->division_id) {
                    $q->orWhere(fn ($q) => $q->where('division_id', $user->division_id)
                        ->whereHas('hierarchyRole', fn ($r) => $r->where('hierarchy_level', '>', $role->hierarchy_level)));
                }
            });
        }

        return $query->get()->sortBy([
            fn ($a, $b) => ($b->id === $user->id) <=> ($a->id === $user->id),
            fn ($a, $b) => ($a->hierarchyRole?->hierarchy_level ?? 999) <=> ($b->hierarchyRole?->hierarchy_level ?? 999),
            fn ($a, $b) => strcasecmp($a->display_name, $b->display_name),
        ])->values();
    }

    public function isVisibleTo(?User $user): bool
    {
        return static::visibleTo($user)->whereKey($this->getKey())->exists();
    }

    /**
     * Project terkait (opsional), mis. task instalasi / maintenance.
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function opportunity(): BelongsTo
    {
        return $this->belongsTo(Opportunity::class);
    }

    public function accountCompanyId(): ?int
    {
        return $this->lead?->account_companies_id
            ?? $this->opportunity?->account_companies_id
            ?? $this->accountContact?->account_companies_id
            ?? $this->project?->company_id
            ?? $this->sourceActivity?->accountCompanyId();
    }

    public function accountContactId(): ?int
    {
        return $this->account_contact_id
            ? (int) $this->account_contact_id
            : ($this->lead?->account_contacts_id
                ?? $this->opportunity?->account_contacts_id
                ?? $this->sourceActivity?->accountContactId());
    }

    public function accountCompanyName(): ?string
    {
        $companyId = $this->accountCompanyId();

        return $companyId ? AccountCompany::find($companyId)?->account_name : null;
    }

    /**
     * Link absolut untuk notifikasi WhatsApp.
     */
    public function whatsappUrl(): string
    {
        return route('task-planner.show', $this->id);
    }

    /**
     * Kolom DB bertipe TIME tersimpan "HH:MM:SS"; tampilkan & gunakan "HH:MM"
     * agar input time lintas browser konsisten.
     */
    public function getTimeAttribute($value)
    {
        return $value ? substr($value, 0, 5) : null;
    }

    public function sourceActivity(): BelongsTo
    {
        return $this->belongsTo(Activity::class, 'activity_id');
    }

    public function visits(): HasMany
    {
        return $this->hasMany(TaskVisit::class);
    }

    public function proposals(): HasMany
    {
        return $this->hasMany(TaskProposal::class);
    }

    public function quoteConfigurations(): HasMany
    {
        return $this->hasMany(QuoteConfiguration::class);
    }

    public function quotations(): HasMany
    {
        return $this->hasMany(Quotation::class);
    }
}
