<?php

namespace App\Services;

use App\Models\Project;
use App\Models\ProjectBillingTerm;
use App\Models\User;
use App\Models\UserAccessControl;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

/**
 * Notifikasi project (aplikasi + WhatsApp personal). Terpisah dari notifikasi
 * Task & pengingat cron: pelaku aksi tidak menerima, satu pesan per orang.
 */
class ProjectNotifier
{
    /**
     * Termin dibuka untuk ditagih -> pemegang can_create modul Invoice, kecuali
     * pelaku. Mengembalikan jumlah penerima (0 = tidak ada yang diberi tahu).
     */
    public function termUnlocked(Project $project, ProjectBillingTerm $term): int
    {
        $project->loadMissing('company');
        $actor = Auth::user();

        $recipients = User::whereIn('id', UserAccessControl::where('can_create', true)
            ->whereHas('module', fn ($q) => $q->where('route_name', 'invoice'))
            ->pluck('user_id'))
            ->when($actor, fn ($q) => $q->where('id', '!=', $actor->id))
            ->get();

        if ($recipients->isEmpty()) {
            Log::warning('Notifikasi termin siap ditagih tidak terkirim: belum ada pembuat invoice (can_create Invoice).', [
                'project_id' => $project->id,
                'billing_term_id' => $term->id,
            ]);

            return 0;
        }

        $by = $actor?->display_name ?? 'Sistem';
        $percent = Project::formatNumber($term->percent);
        $amount = Project::formatMoney(round($project->billingBaseAmount() * $term->percent / 100, 2));
        $createUrl = route('invoice.create', ['project_id' => $project->id, 'billing_term_id' => $term->id]);
        $body = 'Termin '.$term->name.' ('.$percent.'%) project '.$project->project_number.' — '.$project->project_name.' sudah dibuka untuk ditagih oleh '.$by.'.';

        foreach ($recipients as $user) {
            $project->notify($user, 'billing_term_unlocked', 'Termin siap ditagih', $body, [
                'project_id' => $project->id,
                'billing_term_id' => $term->id,
                'group_title' => $project->project_number.' — '.$project->project_name,
                'url' => $createUrl,
            ]);
        }

        $whatsapp = app(WhatsAppService::class);
        if ($whatsapp->isConfigured()) {
            $message = implode("\n", [
                'TERMIN SIAP DITAGIH',
                '',
                'Termin "'.$term->name.'" ('.$percent.'%) project '.$project->project_number.' dibuka untuk ditagih oleh '.$by.'.',
                '',
                'Project: '.$project->project_number.' — '.$project->project_name,
                'Customer: '.($project->company?->account_name ?? '-'),
                'Termin: '.$term->name.' · '.$percent.'% ≈ '.$amount,
                'Target tagih: '.($term->target_date?->format('d M Y') ?? '-'),
                '',
                'Buat invoice pada link berikut:',
                '',
                $createUrl,
            ]);

            $sent = false;
            foreach ($recipients as $user) {
                if (! $user->phone_number) {
                    continue;
                }
                if ($sent) {
                    sleep(1);
                }
                $whatsapp->sendText($user->phone_number, $message);
                $sent = true;
            }
        }

        return $recipients->count();
    }
}
