<?php

namespace App\Support;

use App\Models\DirectPurchase;
use App\Models\MaterialRequest;
use App\Models\MaterialRequestItem;
use Illuminate\Support\Collection;

/**
 * Menelusuri asal item Direct Purchase dari Material Request (dipakai Form Pengajuan
 * Uang). Item DP tidak menyimpan link ke MR — saat "Add from Material Request"
 * kebutuhan beberapa MR satu branch & satu divisi peminta digabung per produk —
 * sehingga asal ditebak dengan aturan:
 *   item MR dengan produk sama, MR sudah disetujui sebelum DP dibuat, belum ditutup
 *   saat itu, dan masih punya sisa qty saat DP dibuat (serah terima sebelum DP dibuat).
 * Bila cocok dengan MR dari beberapa divisi peminta, dipakai divisi dengan item DP
 * terbanyak (satu DP = satu divisi peminta).
 */
class DirectPurchaseSources
{
    /**
     * @return array{
     *     by_item: Collection<int, Collection<int, MaterialRequest>>,
     *     requests: Collection<int, MaterialRequest>,
     *     projects: Collection,
     *     approvers: Collection,
     *     division: ?\App\Models\Division
     * }
     */
    public static function for(DirectPurchase $dp): array
    {
        $productIds = $dp->items->pluck('master_product_id')->filter()->unique()->values();
        $cutoff = $dp->created_at ?? now();

        $candidates = $productIds->isEmpty() ? collect() : MaterialRequestItem::query()
            ->whereIn('master_product_id', $productIds)
            ->whereHas('materialRequest', fn ($q) => $q
                ->whereIn('status', [MaterialRequest::STATUS_APPROVED, MaterialRequest::STATUS_COMPLETED])
                ->whereNotNull('approved_at')
                ->where('approved_at', '<=', $cutoff)
                ->where(fn ($c) => $c->whereNull('closed_at')->orWhere('closed_at', '>', $cutoff)))
            ->with(['materialRequest.project.salesAchievements.salesPerson', 'materialRequest.approver.division', 'materialRequest.creator.division', 'handoverItems.materialHandover'])
            ->get()
            ->filter(function (MaterialRequestItem $item) use ($cutoff) {
                $handedBefore = $item->handoverItems
                    ->filter(fn ($h) => $h->materialHandover && $h->materialHandover->created_at <= $cutoff)
                    ->sum('qty');

                return (float) $item->qty - (float) $handedBefore > 0.00001;
            });

        // Satu DP = satu divisi peminta: pilih divisi dengan item DP terbanyak yang cocok.
        $divisionId = $candidates
            ->groupBy(fn (MaterialRequestItem $i) => (int) $i->materialRequest->creator?->division_id)
            ->map(fn ($items) => $items->pluck('master_product_id')->unique()->count())
            ->sortDesc()
            ->keys()
            ->first();
        $matches = $candidates->filter(fn (MaterialRequestItem $i) => (int) $i->materialRequest->creator?->division_id === (int) $divisionId);

        $byProduct = $matches->groupBy('master_product_id');
        $byItem = $dp->items->mapWithKeys(fn ($item) => [
            $item->id => ($byProduct[$item->master_product_id] ?? collect())
                ->pluck('materialRequest')->unique('id')->sortBy('request_number')->values(),
        ]);

        $requests = $matches->pluck('materialRequest')->unique('id')->sortBy('request_number')->values();

        return [
            'by_item' => $byItem,
            'requests' => $requests,
            'projects' => $requests->pluck('project')->filter()->unique('id')->sortBy('project_number')->values(),
            'approvers' => $requests->pluck('approver')->filter()->unique('id')->values(),
            'division' => $requests->first()?->creator?->division,
        ];
    }
}
