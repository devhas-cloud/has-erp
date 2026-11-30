<?php

namespace App\Services;

use App\Models\Quotation;
use App\Models\QuoteConfiguration;
use App\Models\Task;
use App\Models\User;
use App\Support\ModuleAccess;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

/**
 * Notifikasi dokumen Quote Configuration (5 divisi) & Quotation: notif aplikasi
 * + WhatsApp personal. Terpisah dari notifikasi Task (TaskWhatsAppNotifier):
 * tidak mengumumkan status task, tidak dikirim ke grup penanganan, pelaku
 * aksi tidak menerima, satu pesan per orang per aksi.
 *
 * Penerima approval = peserta task (creator + assignee) yang punya can_approve,
 * selain pembuat dokumen. Config juga wajib satu divisi dengan pembuatnya.
 * Tanpa approver -> pembuat diberi tahu & dicatat di log. Quotation tanpa task
 * -> semua pemegang can_approve MOD_QUOTATION.
 */
class QuoteWorkflowNotifier
{
    public const QUOTATION_MODULE = 'MOD_QUOTATION';

    // ---- Quote Configuration ----

    public function configSubmitted(QuoteConfiguration $config, string $moduleCode, string $routePrefix): void
    {
        $config->loadMissing(['creator', 'division', 'task.assignees', 'task.creator']);
        $creator = $config->creator;
        if (! $creator) {
            return;
        }

        $approvers = $this->taskParticipants($config->task)
            ->whereIn('id', ModuleAccess::approverUserIds($moduleCode))
            ->filter(fn (User $u) => $creator->division_id && (int) $u->division_id === (int) $creator->division_id)
            ->reject(fn (User $u) => $u->id === $creator->id)
            ->values();

        $label = $this->configLabel($config);
        $url = route($routePrefix.'.show', $config->id);

        if ($approvers->isEmpty()) {
            $this->noApprover($config, $creator, $label, $url, ['quote_configuration_id' => $config->id, 'task_id' => $config->task_id]);

            return;
        }

        $this->send($config, $approvers, 'quotation_approval_required', 'Quote Configuration Menunggu Approval',
            "{$label} dari {$creator->display_name} menunggu approval Anda.",
            $this->message('QUOTE CONFIGURATION MENUNGGU APPROVAL', "{$label} dari {$creator->display_name} menunggu approval Anda.", $this->configLines($config), 'Periksa dan setujui pada link berikut:', $url),
            ['quote_configuration_id' => $config->id, 'task_id' => $config->task_id, 'url' => $url]);
    }

    /**
     * Config disetujui -> pembuat. Bila semua config versi terakhir task sudah
     * Approved -> ASSIGNEE task (pembuat task tidak dihitung) yang punya
     * can_create MOD_QUOTATION (quotation bisa dibuat); bila pembuat config
     * termasuk, pesannya digabung.
     */
    public function configApproved(QuoteConfiguration $config, string $routePrefix): void
    {
        $config->loadMissing(['creator', 'division', 'task.assignees', 'task.creator']);
        $label = $this->configLabel($config);
        $url = route($routePrefix.'.show', $config->id);
        $by = $this->actorName();
        $data = ['quote_configuration_id' => $config->id, 'task_id' => $config->task_id];

        $ready = $config->task && $this->allConfigsApproved($config->task)
            ? $config->task->assignees->whereIn('id', ModuleAccess::creatorUserIds(self::QUOTATION_MODULE))->values()
            : collect();
        $readyLine = $config->task ? 'Semua Quote Configuration untuk task "'.trim($config->task->title).'" sudah Approved — quotation bisa dibuat.' : null;
        $taskUrl = $config->task ? route('task-planner.show', $config->task_id) : null;

        $creator = $config->creator;
        if ($creator) {
            $mergeReady = $ready->contains('id', $creator->id);
            $extra = $mergeReady ? [$readyLine] : [];
            $this->send($config, collect([$creator]), 'quotation_approved', 'Quote Configuration Disetujui',
                "{$label} telah disetujui oleh {$by}.".($mergeReady ? ' '.$readyLine : ''),
                $this->message('QUOTE CONFIGURATION DISETUJUI', "{$label} telah disetujui oleh {$by}.", [...$this->configLines($config), ...$extra], 'Detail pada link berikut:', $url),
                $data + ['url' => $url]);
        }

        $others = $ready->reject(fn (User $u) => $creator && $u->id === $creator->id)->values();
        if ($others->isNotEmpty()) {
            $this->send($config, $others, 'quotation_ready', 'Quotation Siap Dibuat', $readyLine,
                $this->message('QUOTATION SIAP DIBUAT', $readyLine, $this->configLines($config), 'Buka task pada link berikut:', $taskUrl),
                $data + ['url' => $taskUrl]);
        }
    }

    public function configRejected(QuoteConfiguration $config, string $routePrefix, string $note): void
    {
        $config->loadMissing(['creator', 'division', 'task']);
        $label = $this->configLabel($config);
        $url = route($routePrefix.'.show', $config->id);
        $by = $this->actorName();

        $this->send($config, collect([$config->creator])->filter(), 'quotation_rejected', 'Quote Configuration Ditolak',
            "{$label} ditolak oleh {$by}. Alasan: {$note}",
            $this->message('QUOTE CONFIGURATION DITOLAK', "{$label} ditolak oleh {$by}. Silakan revisi dan submit ulang.", [...$this->configLines($config), 'Alasan: '.$this->oneLine($note)], 'Detail pada link berikut:', $url),
            ['quote_configuration_id' => $config->id, 'task_id' => $config->task_id, 'url' => $url]);
    }

    public function configUnlocked(QuoteConfiguration $config, string $routePrefix): void
    {
        $config->loadMissing(['creator', 'division', 'task']);
        $label = $this->configLabel($config);
        $url = route($routePrefix.'.show', $config->id);
        $by = $this->actorName();

        $this->send($config, collect([$config->creator])->filter(), 'quotation_unlocked', 'Quote Configuration Dibuka Kunci',
            "{$label} dibuka kuncinya oleh {$by}. Anda dapat membuat revisi.",
            $this->message('QUOTE CONFIGURATION DIBUKA KUNCI', "{$label} dibuka kuncinya oleh {$by}. Anda dapat membuat revisi.", $this->configLines($config), 'Buat revisi pada link berikut:', $url),
            ['quote_configuration_id' => $config->id, 'task_id' => $config->task_id, 'url' => $url]);
    }

    // ---- Quotation ----

    public function quotationSubmitted(Quotation $quotation): void
    {
        $quotation->loadMissing(['creator', 'task.assignees', 'task.creator']);
        $creator = $quotation->creator;
        if (! $creator) {
            return;
        }

        $approverIds = ModuleAccess::approverUserIds(self::QUOTATION_MODULE);
        $pool = $quotation->task
            ? $this->taskParticipants($quotation->task)
            : User::whereIn('id', $approverIds)->get();
        $approvers = $pool->whereIn('id', $approverIds)->reject(fn (User $u) => $u->id === $creator->id)->values();

        $label = $this->quotationLabel($quotation);
        $url = route('quotation.show', $quotation->id);
        $data = ['quotation_id' => $quotation->id, 'task_id' => $quotation->task_id];

        if ($approvers->isEmpty()) {
            $this->noApprover($quotation, $creator, $label, $url, $data);

            return;
        }

        $this->send($quotation, $approvers, 'quotation_approval_required', 'Quotation Menunggu Approval',
            "{$label} dari {$creator->display_name} menunggu approval Anda.",
            $this->message('QUOTATION MENUNGGU APPROVAL', "{$label} dari {$creator->display_name} menunggu approval Anda.", $this->quotationLines($quotation), 'Periksa dan setujui pada link berikut:', $url),
            $data + ['url' => $url]);
    }

    /** Disetujui -> pembuat quotation + pembuat task (digabung bila sama). */
    public function quotationApproved(Quotation $quotation): void
    {
        $quotation->loadMissing(['creator', 'task.creator']);
        $label = $this->quotationLabel($quotation);
        $url = route('quotation.show', $quotation->id);
        $by = $this->actorName();
        $extra = $quotation->task ? ['Task Quote "'.trim($quotation->task->title).'" sudah bisa diselesaikan (Complete Task).'] : [];

        $this->send($quotation, collect([$quotation->creator, $quotation->task?->creator])->filter()->unique('id'),
            'quotation_approved', 'Quotation Disetujui', "{$label} telah disetujui oleh {$by}.",
            $this->message('QUOTATION DISETUJUI', "{$label} telah disetujui oleh {$by}.", [...$this->quotationLines($quotation), ...$extra], 'Detail pada link berikut:', $url),
            ['quotation_id' => $quotation->id, 'task_id' => $quotation->task_id, 'url' => $url]);
    }

    public function quotationRejected(Quotation $quotation, string $note): void
    {
        $quotation->loadMissing(['creator', 'task']);
        $label = $this->quotationLabel($quotation);
        $url = route('quotation.show', $quotation->id);
        $by = $this->actorName();

        $this->send($quotation, collect([$quotation->creator])->filter(), 'quotation_rejected', 'Quotation Ditolak',
            "{$label} ditolak oleh {$by}. Alasan: {$note}",
            $this->message('QUOTATION DITOLAK', "{$label} ditolak oleh {$by}. Silakan revisi dan submit ulang.", [...$this->quotationLines($quotation), 'Alasan: '.$this->oneLine($note)], 'Detail pada link berikut:', $url),
            ['quotation_id' => $quotation->id, 'task_id' => $quotation->task_id, 'url' => $url]);
    }

    public function quotationUnlocked(Quotation $quotation): void
    {
        $quotation->loadMissing(['creator', 'task']);
        $label = $this->quotationLabel($quotation);
        $url = route('quotation.show', $quotation->id);
        $by = $this->actorName();

        $this->send($quotation, collect([$quotation->creator])->filter(), 'quotation_unlocked', 'Quotation Dibuka Kunci',
            "{$label} dibuka kuncinya oleh {$by}. Anda dapat membuat revisi.",
            $this->message('QUOTATION DIBUKA KUNCI', "{$label} dibuka kuncinya oleh {$by}. Anda dapat membuat revisi.", $this->quotationLines($quotation), 'Buat revisi pada link berikut:', $url),
            ['quotation_id' => $quotation->id, 'task_id' => $quotation->task_id, 'url' => $url]);
    }

    // ---- Internal ----

    /**
     * Notif aplikasi + WA personal ke penerima, tanpa pelaku aksi.
     *
     * @param  Collection<int, User>  $recipients
     */
    private function send(Model $document, Collection $recipients, string $type, string $title, string $body, string $waMessage, array $data): void
    {
        $actorId = Auth::id();
        $recipients = $recipients->filter()->unique('id')->reject(fn (User $u) => $actorId && $u->id === $actorId)->values();
        if ($recipients->isEmpty()) {
            return;
        }

        foreach ($recipients as $user) {
            $document->notify($user, $type, $title, $body, $data);
        }

        $whatsapp = app(WhatsAppService::class);
        if (! $whatsapp->isConfigured()) {
            return;
        }

        $sent = false;
        foreach ($recipients as $user) {
            if (! $user->phone_number) {
                continue;
            }
            if ($sent) {
                sleep(1);
            }
            $whatsapp->sendText($user->phone_number, $waMessage);
            $sent = true;
        }
    }

    /** Tidak ada approver di assignment: beri tahu pembuat & catat di log. */
    private function noApprover(Model $document, User $creator, string $label, string $url, array $data): void
    {
        Log::warning('Notifikasi approval dilewati: tidak ada approver pada assignment task.', [
            'document' => class_basename($document), 'id' => $document->getKey(), 'task_id' => $data['task_id'] ?? null,
        ]);

        $text = "{$label} sudah di-submit, tetapi tidak ada approver pada task ini. Hubungi atasan agar dokumen di-approve.";
        $document->notify($creator, 'quotation_no_approver', 'Tidak Ada Approver', $text, $data + ['url' => $url]);

        $whatsapp = app(WhatsAppService::class);
        if ($whatsapp->isConfigured() && $creator->phone_number) {
            $whatsapp->sendText($creator->phone_number, $this->message('TIDAK ADA APPROVER', $text, [], 'Detail pada link berikut:', $url));
        }
    }

    /** Creator + assignee task (unik). */
    private function taskParticipants(?Task $task): Collection
    {
        if (! $task) {
            return collect();
        }
        $task->loadMissing(['creator', 'assignees']);

        return collect([$task->creator])->merge($task->assignees)->filter()->unique('id')->values();
    }

    private function allConfigsApproved(Task $task): bool
    {
        $current = QuoteConfiguration::where('task_id', $task->id)->where('is_current', true);

        return (clone $current)->exists()
            && ! (clone $current)->where('status', '!=', QuoteConfiguration::STATUS_APPROVED)->exists();
    }

    private function configLabel(QuoteConfiguration $config): string
    {
        return 'Quote Configuration '.($config->division?->division_name ?? '').' v'.($config->version ?? 1);
    }

    private function quotationLabel(Quotation $quotation): string
    {
        return 'Quotation '.($quotation->quotation_number ?: '#'.$quotation->id);
    }

    private function configLines(QuoteConfiguration $config): array
    {
        return [
            'Task: '.($config->task ? trim($config->task->title) : '-'),
            'Perusahaan: '.($config->task?->accountCompanyName() ?? '-'),
            'Divisi: '.($config->division?->division_name ?? '-'),
            'Dibuat oleh: '.($config->creator?->display_name ?? '-'),
        ];
    }

    private function quotationLines(Quotation $quotation): array
    {
        return [
            'Nomor: '.($quotation->quotation_number ?: '-'),
            'Kepada: '.($quotation->to_name ?: '-'),
            'Task: '.($quotation->task ? trim($quotation->task->title) : '-'),
            'Dibuat oleh: '.($quotation->creator?->display_name ?? '-'),
        ];
    }

    private function message(string $title, string $intro, array $lines, string $linkLabel, ?string $url): string
    {
        return implode("\n", array_filter([
            $title, '', $intro, '', ...$lines, '', $linkLabel, '', $url,
        ], fn ($line) => $line !== null));
    }

    private function actorName(): string
    {
        return Auth::user()?->display_name ?? 'Sistem';
    }

    private function oneLine(string $text): string
    {
        return preg_replace('/\s+/', ' ', trim($text)) ?: '-';
    }
}
