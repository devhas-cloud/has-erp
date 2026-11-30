<?php

namespace App\Services;

use App\Models\Task;
use App\Models\TaskActivity;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Notifikasi WhatsApp langsung (dipicu aksi user, terpisah dari pengingat cron
 * 08:00 di TaskAlertService dan tidak diatur alert_type):
 * task baru, assignee tambahan, menunggu approval, approve/done, reject, batal,
 * tenggat diubah, dan mention.
 *
 * Tujuan pengiriman (deliver):
 * 1. Grup WhatsApp penanganan.
 * 2. Grup WhatsApp khusus task.
 * 3. WhatsApp personal penerima.
 * Grup yang ID-nya belum diisi dialihkan ke personal.
 *
 * Assignee tambahan & reminder approval selalu personal.
 * Kegagalan notifikasi tidak boleh mengganggu proses task.
 */
class TaskWhatsAppNotifier
{
    public function notifyNewTask(Task $task, array $assignees): void
    {
        $task->loadMissing([
            'creator',
            'category',
            'handlingGroup',
            'whatsappGroup',
        ]);

        $whatsapp = app(WhatsAppService::class);

        if (! $whatsapp->isConfigured()) {
            return;
        }

        $this->deliver($whatsapp, $task, $assignees, $this->buildNewTaskMessage($task));
    }

    /**
     * Notifikasi untuk assignee yang baru ditambahkan saat task diedit.
     * Notifikasi dikirim secara personal agar tidak mengulang pesan grup.
     */
    public function notifyAssigneesAdded(
        Task $task,
        array $assignees
    ): void {
        if (empty($assignees)) {
            return;
        }

        $task->loadMissing(['creator', 'category']);

        $whatsapp = app(WhatsAppService::class);

        if (! $whatsapp->isConfigured()) {
            return;
        }

        $this->sendToUsers($whatsapp, $task, $assignees);
    }

    /**
     * Reminder approval dikirim sekali saat status menjadi waiting_approval.
     */
    public function notifyApprovalRequired(Task $task): void
    {
        $task->loadMissing(['creator', 'category']);

        $whatsapp = app(WhatsAppService::class);

        if (! $whatsapp->isConfigured()) {
            return;
        }

        $phoneNumber = $task->creator?->phone_number;

        if (! $phoneNumber) {
            Log::info(
                'Notifikasi approval WA dilewati: creator tidak memiliki nomor HP.',
                ['task_id' => $task->id]
            );

            return;
        }

        $whatsapp->sendText($phoneNumber, $this->buildApprovalMessage($task));
    }

    /**
     * Task selesai: disetujui creator (dari Waiting Approval) atau langsung Done.
     * Personal: creator + assignee, kecuali pelaku.
     */
    public function notifyDone(Task $task, ?User $actor, bool $approved): void
    {
        $this->send($task, $this->participants($task, $actor), fn () => $this->eventMessage(
            $task,
            $approved ? 'TUGAS DISETUJUI' : 'TUGAS SELESAI',
            $approved
                ? 'Tugas telah disetujui oleh '.$this->name($actor).' dan dinyatakan selesai.'
                : 'Tugas telah diselesaikan oleh '.$this->name($actor).'.',
        ));
    }

    /**
     * Hasil pekerjaan ditolak creator (Waiting Approval -> In Progress).
     * Personal: assignee selain creator & pelaku.
     */
    public function notifyRejected(Task $task, ?User $actor, string $reason): void
    {
        $recipients = $this->participants($task, $actor)->reject(fn (User $u) => $u->id === $task->creator_id);

        $this->send($task, $recipients, fn () => $this->eventMessage(
            $task,
            'TUGAS DITOLAK',
            'Hasil pekerjaan ditolak oleh '.$this->name($actor).'. Status kembali ke In Progress, mohon ditindaklanjuti kembali.',
            ['Alasan: '.(preg_replace('/\s+/', ' ', trim($reason)) ?: '-')],
        ));
    }

    /** Task dibatalkan. Personal: creator + assignee, kecuali pelaku. */
    public function notifyCancelled(Task $task, ?User $actor): void
    {
        $reason = preg_replace('/\s+/', ' ', trim((string) $task->cancel_reason)) ?: '-';

        $this->send($task, $this->participants($task, $actor), fn () => $this->eventMessage(
            $task,
            'TUGAS DIBATALKAN',
            'Tugas dibatalkan oleh '.$this->name($actor).'. Tidak perlu ditindaklanjuti lagi.',
            ['Alasan: '.$reason],
        ));
    }

    /**
     * Tenggat / jam diubah. Personal: penerima yang dipilih pemanggil
     * (assignee lama, tanpa pelaku).
     *
     * @param  User[]  $recipients
     */
    public function notifyDueChanged(Task $task, ?User $actor, ?string $oldDue, ?string $oldTime, array $recipients): void
    {
        $this->send($task, collect($recipients), fn () => $this->eventMessage(
            $task,
            'PERUBAHAN TENGGAT TUGAS',
            'Tenggat tugas diubah oleh '.$this->name($actor).'.',
            [
                'Tenggat lama: '.$this->dueLabel($oldDue, $oldTime),
                'Tenggat baru: '.$this->dueLabel($task->due_date?->toDateString(), $task->time),
            ],
        ));
    }

    /**
     * Mention @username pada diskusi task. Link langsung ke komentar
     * (query ?activity= tetap terbawa saat harus login dulu; #activity- untuk gulir).
     *
     * @param  User[]  $mentioned
     */
    public function notifyMentioned(Task $task, TaskActivity $activity, ?User $actor, array $mentioned): void
    {
        $mentioned = collect($mentioned)->reject(fn (User $u) => $actor && $u->id === $actor->id)->unique('id')->values();
        if ($mentioned->isEmpty()) {
            return;
        }

        $snippet = Str::limit(preg_replace('/\s+/', ' ', trim((string) $activity->content)), 200);
        $link = $task->whatsappUrl().'?activity='.$activity->id.'#activity-'.$activity->id;

        $this->send($task, $mentioned, fn (bool $toGroup) => implode("\n", [
            'ANDA DISEBUT DALAM DISKUSI TUGAS',
            '',
            $this->name($actor).' menyebut '.($toGroup ? $mentioned->map(fn (User $u) => $u->display_name)->join(', ') : 'Anda').' pada diskusi tugas berikut.',
            '',
            ...$this->commonLines($task),
            '',
            'Komentar:',
            '"'.$snippet.'"',
            '',
            'Lihat komentar pada link berikut:',
            '',
            $link,
        ]));
    }

    /**
     * Kirim pesan kejadian lewat deliver(); $build menerima true bila tujuan grup.
     *
     * @param  Collection<int, User>  $recipients
     */
    private function send(Task $task, Collection $recipients, \Closure $build): void
    {
        $task->loadMissing(['creator', 'category', 'handlingGroup', 'whatsappGroup']);

        $whatsapp = app(WhatsAppService::class);
        if (! $whatsapp->isConfigured()) {
            return;
        }

        $toGroup = $this->groupJid($task) !== null;
        if (! $toGroup && $recipients->isEmpty()) {
            return;
        }

        $this->deliver($whatsapp, $task, $recipients->values()->all(), $build($toGroup));
    }

    /**
     * Tujuan: grup penanganan -> grup WA task -> personal. Grup yang ID-nya
     * kosong dicatat lalu dialihkan ke personal.
     *
     * @param  User[]  $recipients
     */
    private function deliver(WhatsAppService $whatsapp, Task $task, array $recipients, string $message): void
    {
        $groupJid = $this->groupJid($task);
        if ($groupJid !== null) {
            $whatsapp->sendToGroup($groupJid, $message);

            return;
        }

        if ($task->handling_group_id || $task->whatsapp_group_id) {
            Log::info('Notifikasi WA: ID grup belum diisi, dialihkan ke personal.', [
                'task_id' => $task->id,
                'handling_group_id' => $task->handling_group_id,
                'whatsapp_group_id' => $task->whatsapp_group_id,
            ]);
        }

        $this->sendToUsers($whatsapp, $task, $recipients, $message);
    }

    /** JID grup tujuan task, null bila tidak ada / belum diisi. */
    private function groupJid(Task $task): ?string
    {
        $jid = $task->handling_group_id
            ? $task->handlingGroup?->whatsapp_group_id
            : ($task->whatsapp_group_id ? $task->whatsappGroup?->group_id : null);

        return filled($jid) ? trim($jid) : null;
    }

    /**
     * Creator + assignee (unik), tanpa pelaku aksi.
     *
     * @return Collection<int, User>
     */
    private function participants(Task $task, ?User $actor): Collection
    {
        $task->loadMissing(['creator', 'assignees']);

        return collect([$task->creator])->merge($task->assignees)
            ->filter()
            ->unique('id')
            ->reject(fn (User $u) => $actor && $u->id === $actor->id)
            ->values();
    }

    private function name(?User $user): string
    {
        return $user?->display_name ?? 'Sistem';
    }

    private function dueLabel(?string $date, ?string $time): string
    {
        if (! $date) {
            return 'Belum ditentukan';
        }

        return \Carbon\Carbon::parse($date)->format('d M Y').($time ? ' '.substr($time, 0, 5) : '');
    }

    private function eventMessage(Task $task, string $title, string $intro, array $extra = []): string
    {
        return implode("\n", [
            $title,
            '',
            $intro,
            '',
            ...$this->commonLines($task),
            ...$extra,
            '',
            'Detail tugas pada link berikut:',
            '',
            $task->whatsappUrl(),
        ]);
    }

    /**
     * Mengirim notifikasi personal kepada assignee yang memiliki nomor HP.
     */
    private function sendToUsers(
        WhatsAppService $whatsapp,
        Task $task,
        array $assignees,
        ?string $message = null
    ): void {
        $message ??= $this->buildNewTaskMessage($task);

        $sent = false;

        foreach ($assignees as $assignee) {
            $phoneNumber = $assignee->phone_number;

            if (! $phoneNumber) {
                continue;
            }

            // Beri jeda antar-pengiriman jika sudah ada pesan yang dikirim.
            if ($sent) {
                sleep(1);
            }

            $whatsapp->sendText($phoneNumber, $message);

            $sent = true;
        }

        if (! $sent) {
            Log::info(
                'Notifikasi WA dilewati: Tidak ada assignee dengan nomor HP.',
                [
                    'task_id' => $task->id,
                ]
            );
        }
    }

    private function buildNewTaskMessage(Task $task): string
    {
        return implode("\n", [
            'INFORMASI TUGAS BARU',
            '',
            'Ada tugas yang perlu diperhatikan dan ditindaklanjuti.',
            '',
            ...$this->commonLines($task),
            '',
            'Mohon bantuannya untuk menyelesaikan tugas ini sesuai tenggat waktu yang telah ditentukan pada link berikut:',
            '',
            $task->whatsappUrl(),
            '',
            'Jika ada hal yang perlu dikoordinasikan, silakan didiskusikan bersama.',
        ]);
    }

    private function buildApprovalMessage(Task $task): string
    {
        $description = preg_replace('/\s+/', ' ', trim((string) $task->description)) ?: '-';

        return implode("\n", [
            'REMINDER APPROVAL',
            '',
            'Ada pekerjaan yang membutuhkan persetujuan anda.',
            '',
            ...$this->commonLines($task),
            'Keterangan: '.$description,
            '',
            'Segera periksa dan setujui pada link berikut:',
            '',
            $task->whatsappUrl(),
            '',
            'Jika ada hal yang perlu dikoordinasikan, silakan didiskusikan bersama.',
        ]);
    }

    private function commonLines(Task $task): array
    {
        return [
            'Judul: '.trim((string) $task->title),
            'Perusahaan: '.($task->accountCompanyName() ?? '-'),
            'Kategori: '.($task->category?->name ?? 'Belum ditentukan'),
            'Tenggat: '.($task->due_date?->format('d M Y') ?? 'Belum ditentukan'),
            'Dari: '.($task->creator?->display_name ?? 'Sistem'),
        ];
    }
}
