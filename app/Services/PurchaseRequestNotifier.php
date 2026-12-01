<?php

namespace App\Services;

use App\Models\GoodsRequest;
use App\Models\Notification;
use App\Models\User;
use App\Support\ModuleAccess;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

/**
 * Notifikasi Purchase Request (GoodsRequest, MOD_GOODS_REQUEST — bukan Material
 * Request produksi): notif aplikasi + WhatsApp personal. WA dikirim setelah
 * respons (afterResponse) agar tombol tidak menunggu banyak pengiriman.
 *
 * - Submit  -> pemegang can_approve PR satu divisi dengan PR, tanpa pembuat.
 * - Approve -> pembuat PR + pemegang can_create Purchase Order (pesan digabung
 *              bila pembuat juga pembuat PO), tanpa pelaku.
 */
class PurchaseRequestNotifier
{
    public const PO_MODULE = 'MOD_PURCHASE_ORDER';

    /** @return int jumlah approver yang diberi tahu (0 = tidak ada). */
    public function submitted(GoodsRequest $request): int
    {
        $request->loadMissing(['creator', 'project', 'division']);
        $creator = $request->creator;

        $approvers = $request->division_id
            ? User::whereIn('id', ModuleAccess::approverUserIds(GoodsRequest::MODULE_CODE))
                ->where('division_id', $request->division_id)
                ->where('id', '!=', $request->created_by)
                ->get()
            : collect();
        $approvers = $this->withoutActor($approvers);

        if ($approvers->isEmpty()) {
            Log::warning('Notifikasi approval Purchase Request dilewati: tidak ada approver lain di divisi yang sama.', [
                'goods_request_id' => $request->id,
                'division_id' => $request->division_id,
            ]);

            return 0;
        }

        $url = route('goods-request.show', $request->id);
        $intro = $request->number_label.' dari '.($creator?->display_name ?? '-').' menunggu approval Anda.';

        $this->deliver($request, $approvers, 'goods_request_approval_required', 'Purchase Request Menunggu Approval', $intro,
            $this->message('PURCHASE REQUEST MENUNGGU APPROVAL', $intro, $this->lines($request), 'Periksa dan setujui pada link berikut:', $url),
            $url);

        return $approvers->count();
    }

    public function approved(GoodsRequest $request): void
    {
        $request->loadMissing(['creator', 'project', 'division']);
        $by = Auth::user()?->display_name ?? 'Sistem';
        $creator = $request->creator;
        $poMakers = $this->withoutActor(User::whereIn('id', ModuleAccess::creatorUserIds(self::PO_MODULE))->get());

        $showUrl = route('goods-request.show', $request->id);
        $poUrl = route('purchase-order.create');
        $poLine = 'Item PR ini sudah bisa dibuatkan Purchase Order.';

        // Pembuat PR: satu pesan (ditambah info PO bila ia juga pembuat PO).
        $toCreator = $this->withoutActor(collect([$creator])->filter());
        if ($toCreator->isNotEmpty()) {
            $alsoPo = $poMakers->contains('id', $creator->id);
            $intro = $request->number_label.' telah disetujui oleh '.$by.'.';
            $this->deliver($request, $toCreator, 'goods_request_approved', 'Purchase Request Disetujui',
                $intro.($alsoPo ? ' '.$poLine : ''),
                $this->message('PURCHASE REQUEST DISETUJUI', $intro, [...$this->lines($request), ...($alsoPo ? [$poLine] : [])], 'Detail pada link berikut:', $showUrl),
                $showUrl);
        }

        $others = $poMakers->reject(fn (User $u) => $creator && $u->id === $creator->id)->values();
        if ($others->isNotEmpty()) {
            $intro = $request->number_label.' telah disetujui oleh '.$by.' dan siap dibuatkan Purchase Order.';
            $this->deliver($request, $others, 'goods_request_ready_for_po', 'Purchase Request Siap Dibuatkan PO', $intro,
                $this->message('PURCHASE REQUEST SIAP DIBUATKAN PO', $intro, $this->lines($request), 'Buat Purchase Order pada link berikut:', $poUrl),
                $poUrl);
        }
    }

    /**
     * Notif aplikasi langsung; WA personal setelah respons.
     *
     * @param  Collection<int, User>  $recipients
     */
    private function deliver(GoodsRequest $request, Collection $recipients, string $type, string $title, string $body, string $waMessage, string $url): void
    {
        foreach ($recipients as $user) {
            Notification::create([
                'user_id' => $user->id,
                'type' => $type,
                'title' => $title,
                'body' => $body,
                'notifiable_type' => GoodsRequest::class,
                'notifiable_id' => $request->id,
                'data' => ['goods_request_id' => $request->id, 'url' => $url, 'group_title' => $request->number_label],
            ]);
        }

        $phones = $recipients->pluck('phone_number')->filter()->values()->all();
        if (! $phones) {
            return;
        }

        dispatch(function () use ($phones, $waMessage) {
            $whatsapp = app(WhatsAppService::class);
            if (! $whatsapp->isConfigured()) {
                return;
            }
            foreach ($phones as $i => $phone) {
                if ($i > 0) {
                    sleep(1);
                }
                $whatsapp->sendText($phone, $waMessage);
            }
        })->afterResponse();
    }

    /** @param  Collection<int, User>  $users */
    private function withoutActor(Collection $users): Collection
    {
        $actorId = Auth::id();

        return $users->filter()->unique('id')->reject(fn (User $u) => $actorId && $u->id === $actorId)->values();
    }

    private function lines(GoodsRequest $request): array
    {
        return [
            'Nomor: '.$request->number_label,
            'Tujuan: '.$request->purpose_label,
            'Project: '.($request->isForProject() ? trim(($request->project?->project_number ?? '-').' — '.($request->project?->project_name ?? '')) : 'Stock / Internal'),
            'Divisi: '.($request->division?->division_name ?? '-'),
            'Jumlah item: '.$request->items()->count(),
            'Dibuat oleh: '.($request->creator?->display_name ?? '-'),
        ];
    }

    private function message(string $title, string $intro, array $lines, string $linkLabel, string $url): string
    {
        return implode("\n", [$title, '', $intro, '', ...$lines, '', $linkLabel, '', $url]);
    }
}
