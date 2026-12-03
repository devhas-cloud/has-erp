<?php

namespace App\Services;

use App\Models\Task;
use App\Models\WhatsAppMessage;
use Illuminate\Support\Facades\Log;

/**
 * Pengingat tenggat task (cron 08:00): tenggat hari ini dan besok. Task yang
 * sudah lewat tenggat sementara tidak dikirim (lihat kondisi due_date); judul
 * "TUGAS MELEWATI TENGGAT" di buildMessage() disiapkan untuk saat diaktifkan. Hanya task
 * dengan alert_type selain none; Waiting Approval dilewati (creator sudah
 * mendapat reminder approval). Terpisah dari notifikasi langsung
 * (TaskWhatsAppNotifier).
 */
class TaskAlertService
{
    public function sendAlerts(): array
    {
        $tasks = Task::with(['creator', 'category', 'assignees', 'whatsappGroup', 'handlingGroup'])
            // whereDate, bukan perbandingan langsung: due_date bertipe datetime.
            // Pengingat lewat tenggat DINONAKTIFKAN sementara (belum digunakan).
            // Aktifkan kembali dengan mengganti dua baris di bawah menjadi:
            // ->whereDate('due_date', '<=', today()->addDay())
            ->whereDate('due_date', '>=', today())
            ->whereDate('due_date', '<=', today()->addDay())
            ->whereNotIn('status', ['done', 'cancelled', 'waiting_approval'])
            ->where('alert_type', '!=', 'none')
            // ->where('is_alert_sent', false)
            ->get();

        $sent = 0;
        $failed = 0;
        $skipped = 0;
        $outbox = app(WhatsAppOutbox::class);
        $expires = now()->endOfDay();

        foreach ($tasks as $task) {
            $message = $this->buildMessage($task);
            $targets = $this->resolveTargets($task);

            if (empty($targets['personal']) && empty($targets['groups'])) {
                Log::info('Task alert skipped — no recipients', ['task_id' => $task->id]);
                $skipped++;

                continue;
            }

            $allSent = true;

            // Masuk antrian prioritas rendah; worker yang memberi jeda antar-pesan.
            $queued = [
                ...array_map(fn ($number) => $outbox->toNumber($number, $message, 'task', 'due_alert', $task,
                    priority: WhatsAppMessage::PRIORITY_LOW, expiresAt: $expires), $targets['personal']),
                ...array_map(fn ($jid) => $outbox->toGroup($jid, $message, 'task', 'due_alert', $task,
                    priority: WhatsAppMessage::PRIORITY_LOW, expiresAt: $expires), $targets['groups']),
            ];

            foreach ($queued as $row) {
                if (WhatsAppOutbox::accepted($row)) {
                    $sent++;
                } else {
                    $failed++;
                    $allSent = false;
                }
            }

            if ($allSent) {
                $task->update(['is_alert_sent' => true]);
            }

            Log::info('Task alert processed', [
                'task_id' => $task->id,
                'title' => $task->title,
                'due_date' => $task->due_date->format('Y-m-d'),
                'recipients' => $targets['personal'],
                'groups' => $targets['groups'],
                'all_sent' => $allSent,
            ]);
        }

        Log::info('Task alert batch complete', [
            'total' => count($tasks),
            'sent' => $sent,
            'failed' => $failed,
            'skipped' => $skipped,
        ]);

        return [
            'total' => count($tasks),
            'sent' => $sent,
            'failed' => $failed,
            'skipped' => $skipped,
        ];
    }

    /**
     * Pisahkan target personal (nomor, dikirim via sendText) dari grup
     * (JID "xxxx@g.us", dikirim via sendToGroup — JID tidak boleh dinormalisasi).
     *
     * Dua kategori, sama seperti notifikasi task baru:
     * - task dengan penanganan -> hanya grup WA penanganan (alert_target diabaikan)
     * - task tanpa penanganan  -> ikut alert_target seperti biasa
     */
    private function resolveTargets(Task $task): array
    {
        $personal = [];
        $groups = [];

        if ($task->handling_group_id) {
            $groupJid = $task->handlingGroup?->whatsapp_group_id;
            if ($groupJid) {
                $groups[] = trim($groupJid);
            } else {
                Log::info('Task alert: penanganan tanpa WA Group ID — dilewati', [
                    'task_id' => $task->id,
                    'handling_group_id' => $task->handling_group_id,
                ]);
            }

            return ['personal' => [], 'groups' => array_values(array_unique($groups))];
        }

        if (in_array($task->alert_target, ['personal', 'both'])) {
            if ($task->creator?->phone_number) {
                $personal[] = $this->normalizeNumber($task->creator->phone_number);
            }

            foreach ($task->assignees as $assignee) {
                if ($assignee->phone_number) {
                    $personal[] = $this->normalizeNumber($assignee->phone_number);
                }
            }
        }

        if (in_array($task->alert_target, ['group', 'both'])) {
            $groupJid = $task->whatsappGroup?->group_id;
            if ($groupJid) {
                $groups[] = trim($groupJid);
            }
        }

        return [
            'personal' => array_values(array_unique($personal)),
            'groups' => array_values(array_unique($groups)),
        ];
    }

    private function normalizeNumber(string $raw): string
    {
        $number = preg_replace('/[^0-9]/', '', $raw);

        if (str_starts_with($number, '0')) {
            $number = '62'.substr($number, 1);
        }

        return $number;
    }

    private function buildMessage(Task $task): string
    {
        $due = $task->due_date->copy()->startOfDay();
        $lateDays = (int) $due->diffInDays(today(), false);

        [$title, $intro] = match (true) {
            $lateDays > 0 => ['TUGAS MELEWATI TENGGAT', 'Tugas anda sudah melewati tenggat '.$lateDays.' hari.'],
            $lateDays === 0 => ['REMINDER TUGAS – TENGGAT HARI INI', 'Tugas anda mendekati deadline.'],
            default => ['REMINDER TUGAS – TENGGAT BESOK', 'Tugas anda mendekati deadline.'],
        };

        return implode("\n", [
            $title,
            '',
            $intro,
            '',
            'Judul: '.trim((string) $task->title),
            'Perusahaan: '.($task->accountCompanyName() ?? '-'),
            'Kategori: '.($task->category?->name ?? 'Belum ditentukan'),
            'Tenggat: '.($task->due_date?->format('d M Y') ?? 'Belum ditentukan'),
            'Dari: '.($task->creator?->display_name ?? 'Sistem'),
            '',
            'Segera selesaikan tugas pada link berikut:',
            '',
            $task->whatsappUrl(),
            '',
            'Jika ada hal yang perlu dikoordinasikan, silakan didiskusikan bersama.',
        ]);
    }
}
