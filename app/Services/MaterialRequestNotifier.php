<?php

namespace App\Services;

use App\Models\DirectPurchase;
use App\Models\DirectPurchaseItem;
use App\Models\MaterialRequest;
use App\Models\MaterialRequestItem;
use App\Models\Notification;
use App\Models\Stock;
use App\Models\User;
use App\Support\ModuleAccess;
use App\Support\StockCost;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Notifikasi Material Request (produksi): notif aplikasi + WhatsApp personal
 * (WA setelah respons). Pelaku tidak diberi tahu; satu orang = satu pesan gabungan.
 *
 * 1  Diajukan / diajukan ulang -> pemegang can_approve MR di branch MR (user tanpa
 *    branch = semua branch), tanpa pembuat.
 * 2  Disetujui -> pembuat MR (info), pemegang can_create Material Handover di branch
 *    MR (siap diserahkan), dan pemegang can_create Direct Purchase HANYA bila ada
 *    material yang stoknya kurang (link PDF MR lewat modul Direct Purchase).
 * 3  Ditolak -> pembuat MR (alasan + link perbaiki).
 */
class MaterialRequestNotifier
{
    public const HANDOVER_MODULE = 'MOD_MATERIAL_HANDOVER';

    public const PURCHASE_MODULE = 'MOD_DIRECT_PURCHASE';

    /** @return int jumlah approver yang diberi tahu. */
    public function submitted(MaterialRequest $mr, bool $resubmitted = false): int
    {
        $mr->loadMissing(['creator', 'project', 'branch', 'items.masterProduct']);

        $approvers = $this->withoutActor($this->inBranch(
            User::whereIn('id', ModuleAccess::approverUserIds(MaterialRequest::MODULE_CODE, (int) $mr->created_by))->get(),
            $mr
        ));

        if ($approvers->isEmpty()) {
            Log::warning('Notifikasi approval Material Request dilewati: tidak ada approver lain di branch MR.', [
                'material_request_id' => $mr->id,
                'branch_id' => $mr->branch_id,
            ]);

            return 0;
        }

        $url = route('material-request.show', $mr->id);
        $intro = $mr->request_number.' dari '.($mr->creator?->display_name ?? '-')
            .($resubmitted ? ' telah diperbaiki dan diajukan ulang, menunggu approval Anda.' : ' menunggu approval Anda.');
        $title = $resubmitted ? 'Material Request Diajukan Ulang' : 'Material Request Menunggu Approval';

        foreach ($approvers as $user) {
            $this->deliver($mr, $user, 'material_request_approval_required', $title, $intro,
                $this->message(strtoupper($title), $intro, [...$this->lines($mr), ...$this->itemLines($mr->items)], [['Periksa dan setujui pada link berikut:', $url]]),
                $url);
        }

        return $approvers->count();
    }

    public function approved(MaterialRequest $mr): void
    {
        $mr->loadMissing(['creator', 'project', 'branch', 'items.masterProduct']);
        $by = Auth::user()?->display_name ?? 'Sistem';

        $creator = $mr->creator;
        $handoverUsers = $this->inBranch(User::whereIn('id', ModuleAccess::creatorUserIds(self::HANDOVER_MODULE))->get(), $mr);
        $shortages = $this->shortages($mr);
        $purchaseUsers = $shortages->isEmpty()
            ? collect()
            : User::whereIn('id', ModuleAccess::creatorUserIds(self::PURCHASE_MODULE))->get();

        $recipients = $this->withoutActor(collect([$creator])->merge($handoverUsers)->merge($purchaseUsers));
        $detailUrl = route('material-request.show', $mr->id);
        $handoverUrl = route('material-handover.create', ['material_request_id' => $mr->id]);
        $pdfUrl = route('direct-purchase.material-request-pdf', $mr->id);

        foreach ($recipients as $user) {
            $isCreator = $creator && $user->id === $creator->id;
            $isHandover = $handoverUsers->contains('id', $user->id);
            $isPurchase = $purchaseUsers->contains('id', $user->id);

            $parts = [$mr->request_number.' telah disetujui oleh '.$by.'.'];
            $lines = $this->lines($mr);
            $links = [];
            if ($isHandover) {
                $parts[] = 'Material siap diserahkan ke produksi.';
                $lines = [...$lines, ...$this->itemLines($mr->items)];
                $links[] = ['Buat serah terima pada link berikut:', $handoverUrl];
            }
            if ($isPurchase) {
                $parts[] = 'Ada '.$shortages->count().' material yang stoknya kurang dan perlu dibeli.';
                $lines = [...$lines, '', 'Perlu dibeli:', ...$shortages->map(fn ($s) => '- '.$s['code'].' '.$s['name'].': '.StockCost::qty($s['short']).' '.$s['unit'])->all()];
                $links[] = ['Dokumen Material Request (PDF):', $pdfUrl];
            }
            if ($isCreator && ! $links) {
                $links[] = ['Detail pada link berikut:', $detailUrl];
            }

            [$type, $title, $url] = match (true) {
                $isHandover => ['material_request_ready_for_handover', 'Material Request Siap Diserahkan', $handoverUrl],
                $isPurchase => ['material_request_needs_purchase', 'Material Request Perlu Pembelian', $pdfUrl],
                default => ['material_request_approved', 'Material Request Disetujui', $detailUrl],
            };

            $intro = implode(' ', $parts);
            $this->deliver($mr, $user, $type, $title, $intro, $this->message(strtoupper($title), $intro, $lines, $links), $url);
        }
    }

    public function rejected(MaterialRequest $mr): void
    {
        $mr->loadMissing(['creator', 'project', 'branch']);
        $creator = $this->withoutActor(collect([$mr->creator]))->first();
        if (! $creator) {
            return;
        }

        $by = Auth::user()?->display_name ?? 'Sistem';
        $url = route('material-request.edit', $mr->id);
        $intro = $mr->request_number.' ditolak oleh '.$by.': '.$mr->reject_reason;

        $this->deliver($mr, $creator, 'material_request_rejected', 'Material Request Ditolak', $intro,
            $this->message('MATERIAL REQUEST DITOLAK', $intro, $this->lines($mr), [['Perbaiki lalu ajukan ulang pada link berikut:', $url]]),
            $url);
    }

    /**
     * Material yang stoknya kurang di gudang branch MR (rumus sama dengan pop-up
     * "Add from Material Request"): kebutuhan − stok (bebas + milik project MR) − dalam pembelian.
     *
     * @return Collection<int, array{code: string, name: string, unit: ?string, short: float}>
     */
    public function shortages(MaterialRequest $mr): Collection
    {
        $mr->loadMissing(['items.masterProduct', 'items.handoverItems']);
        $need = $mr->items->groupBy('master_product_id')
            ->map(fn ($items) => round($items->sum(fn (MaterialRequestItem $i) => $i->remainingQty()), 4))
            ->filter(fn ($qty) => $qty > 0);
        if ($need->isEmpty()) {
            return collect();
        }

        $productIds = $need->keys()->all();
        $warehouseIds = DB::table('warehouses')->where('branch_id', $mr->branch_id)->pluck('id')->all();
        $stock = Stock::open()->whereIn('master_product_id', $productIds)->whereIn('warehouse_id', $warehouseIds ?: [0])
            ->where(fn ($q) => $q->whereNull('project_id')->orWhere('project_id', $mr->project_id))
            ->get(['master_product_id', 'qty'])->groupBy('master_product_id')->map->sum('qty');
        $onOrder = DirectPurchaseItem::with('goodsReceiptItems.goodsReceipt')
            ->where('line_type', DirectPurchaseItem::TYPE_ITEM)
            ->whereIn('master_product_id', $productIds)
            ->whereHas('directPurchase', fn ($q) => $q->where('purpose', DirectPurchase::PURPOSE_STOCK)
                ->whereIn('status', [DirectPurchase::STATUS_DRAFT, DirectPurchase::STATUS_WAITING_APPROVAL, DirectPurchase::STATUS_APPROVED]))
            ->get()->groupBy('master_product_id')->map(fn ($items) => $items->sum(fn (DirectPurchaseItem $i) => $i->remainingReceiptQty()));
        $products = $mr->items->pluck('masterProduct', 'master_product_id');

        return $need->map(function ($qty, $productId) use ($stock, $onOrder, $products) {
            $short = round($qty - (float) ($stock[$productId] ?? 0) - (float) ($onOrder[$productId] ?? 0), 4);
            $product = $products[$productId] ?? null;

            return ['code' => $product?->code ?? '-', 'name' => $product?->name ?? '', 'unit' => $product?->unit, 'short' => $short];
        })->filter(fn ($row) => $row['short'] > 0.00001)->values();
    }

    /** Notif aplikasi langsung; WA personal setelah respons. */
    private function deliver(MaterialRequest $mr, User $user, string $type, string $title, string $body, string $waMessage, string $url): void
    {
        Notification::create([
            'user_id' => $user->id,
            'type' => $type,
            'title' => $title,
            'body' => $body,
            'notifiable_type' => MaterialRequest::class,
            'notifiable_id' => $mr->id,
            'data' => ['material_request_id' => $mr->id, 'url' => $url, 'group_title' => $mr->request_number],
        ]);

        $phone = $user->phone_number;
        if (! $phone) {
            return;
        }

        dispatch(function () use ($phone, $waMessage) {
            $whatsapp = app(WhatsAppService::class);
            if ($whatsapp->isConfigured()) {
                $whatsapp->sendText($phone, $waMessage);
            }
        })->afterResponse();
    }

    /** User tanpa branch = semua branch; selain itu hanya branch MR. */
    private function inBranch(Collection $users, MaterialRequest $mr): Collection
    {
        return $users->filter(fn (User $u) => ! $u->branch_id || (int) $u->branch_id === (int) $mr->branch_id)->values();
    }

    /** @param  Collection<int, User|null>  $users */
    private function withoutActor(Collection $users): Collection
    {
        $actorId = Auth::id();

        return $users->filter()->unique('id')->reject(fn (User $u) => $actorId && $u->id === $actorId)->values();
    }

    private function lines(MaterialRequest $mr): array
    {
        return [
            'Nomor: '.$mr->request_number,
            'Project: '.trim(($mr->project?->project_number ?? '-').' — '.($mr->project?->project_name ?? '')),
            'Branch: '.($mr->branch?->name ?? '-'),
            'Tanggal: '.($mr->request_date?->format('d/m/Y') ?? '-'),
            'Diajukan oleh: '.($mr->creator?->display_name ?? '-'),
        ];
    }

    private function itemLines(Collection $items): array
    {
        return ['', 'Material:', ...$items->map(fn (MaterialRequestItem $i) => '- '.($i->masterProduct?->code ?? '-').' '.($i->masterProduct?->name ?? '').': '.StockCost::qty($i->qty).' '.$i->unit)->all()];
    }

    /** @param  array<int, array{0: string, 1: string}>  $links */
    private function message(string $title, string $intro, array $lines, array $links): string
    {
        $out = [$title, '', $intro, '', ...$lines];
        foreach ($links as [$label, $url]) {
            $out = [...$out, '', $label, $url];
        }

        return implode("\n", $out);
    }
}
