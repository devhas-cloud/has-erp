<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ManagesPurchaseDocuments;
use App\Models\Currency;
use App\Models\DirectPurchase;
use App\Models\DirectPurchaseItem;
use App\Models\Division;
use App\Models\Branch;
use App\Models\MasterProduct;
use App\Models\MaterialRequest;
use App\Models\MaterialRequestItem;
use App\Models\Stock;
use App\Models\Project;
use App\Models\Quotation;
use App\Models\Supplier;
use App\Models\SupplierBill;
use App\Support\DirectPurchaseSources;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Modul "Direct Purchase": pembelian langsung tanpa Permintaan Barang / PO formal.
 * Purpose menentukan tujuan barang saat diterima lewat Penerimaan Barang:
 *   - stock   : masuk gudang stok (stok bebas);
 *   - project : masuk gudang sebagai stok milik project;
 *   - direct  : langsung pakai (konfirmasi terima saja, tidak masuk stok).
 * Item wajib master product. Approval satu approver (can_approve). Satu dokumen
 * satu mata uang, tanpa kurs. Tanpa terms/delivery/your ref/diskon.
 */
class DirectPurchaseController extends Controller
{
    use ManagesPurchaseDocuments;

    public function index()
    {
        return view('direct-purchase.index', [
            'suppliers' => DirectPurchase::whereNotNull('supplier_name')->distinct()->orderBy('supplier_name')->pluck('supplier_name'),
        ]);
    }

    public function data(Request $request): JsonResponse
    {
        $query = DirectPurchase::withCount('items')->with('creator');

        $recordsTotal = (clone $query)->count();

        $searchValue = $request->input('search.value');
        if ($searchValue) {
            $query->where(function ($q) use ($searchValue) {
                $q->where('supplier_name', 'like', "%{$searchValue}%")
                    ->orWhere('dp_number', 'like', "%{$searchValue}%")
                    ->orWhereHas('items', fn ($i) => $i->where('part_number', 'like', "%{$searchValue}%"))
                    ->orWhereHas('creator', fn ($u) => $u->where('username', 'like', "%{$searchValue}%")->orWhere('full_name', 'like', "%{$searchValue}%"));
            });
        }

        // Filter bar: status, supplier, tanggal (tanggal dokumen, fallback tanggal dibuat), milik saya.
        $query->when($request->input('supplier'), fn ($q, $supplier) => $q->where('supplier_name', $supplier))
            ->when($request->input('date_from'), fn ($q, $from) => $q->whereRaw('DATE(COALESCE(date, created_at)) >= ?', [$from]))
            ->when($request->input('date_to'), fn ($q, $to) => $q->whereRaw('DATE(COALESCE(date, created_at)) <= ?', [$to]))
            ->when($request->boolean('mine'), fn ($q) => $q->where('created_by', Auth::id()))
            ->when($request->input('purpose'), fn ($q, $purpose) => $q->where('purpose', $purpose));

        $statusCounts = (clone $query)->reorder()->toBase()
            ->select('status')->selectRaw('COUNT(*) as total')->groupBy('status')->pluck('total', 'status');

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        $recordsFiltered = $query->count();

        $start = (int) $request->input('start', 0);
        $length = (int) $request->input('length', 10);

        $orders = $query->orderBy('id', 'desc')->offset($start)->limit($length)->get();

        $data = [];
        foreach ($orders as $i => $dp) {
            $data[] = [
                'DT_RowIndex' => $start + $i + 1,
                'id' => $dp->id,
                'supplier_name' => $dp->supplier_name,
                'dp_number' => $dp->dp_number ?: '—',
                'date' => $dp->date?->format('d/m/Y') ?? '—',
                'item_count' => $dp->items_count,
                'purpose' => $dp->purpose,
                'purpose_label' => $dp->purpose_label,
                'grand_total_label' => $dp->currencyCode().' '.number_format($dp->netTotal(), 2, '.', ','),
                'creator_name' => $dp->creator?->display_name ?? '—',
                'status' => $dp->status,
                'status_label' => $dp->status_label,
                'status_badge' => $dp->statusBadgeHtml(),
                'is_creator' => (int) $dp->created_by === (int) Auth::id(),
            ];
        }

        return response()->json([
            'draw' => (int) $request->input('draw'),
            'recordsTotal' => $recordsTotal,
            'recordsFiltered' => $recordsFiltered,
            'status_counts' => collect(DirectPurchase::STATUS_LABELS)->map(fn ($label, $key) => (int) ($statusCounts[$key] ?? 0)),
            'data' => $data,
        ]);
    }

    public function create()
    {
        return view('direct-purchase.form', [
            'directPurchase' => null,
            'projects' => $this->projectOptions(),
            'items' => [],
            'charges' => [],
            'currencies' => Currency::formOptions(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $this->validateDirectPurchase($request);

        $directPurchase = $this->createWithNumber(fn () => DB::transaction(function () use ($validated) {
            $dp = DirectPurchase::create([
                'supplier_name' => $validated['supplier_name'],
                'supplier_id' => $validated['supplier_id'] ?? null,
                'supplier_phone' => $validated['supplier_phone'] ?? null,
                'dp_number' => DirectPurchase::generateNumber(),
                'date' => $validated['date'] ?? null,
                'payment_term_days' => $validated['payment_term_days'],
                'ppn_percent' => $validated['ppn_percent'] ?? null,
                'purpose' => $validated['purpose'],
                'project_id' => $validated['purpose'] === DirectPurchase::PURPOSE_PROJECT ? $validated['project_id'] : null,
                'status' => DirectPurchase::STATUS_DRAFT,
                'notes' => $validated['notes'] ?? null,
                'request_by_name' => $validated['request_by_name'] ?? null,
                'finance_name' => $validated['finance_name'] ?? null,
                'accounting_name' => $validated['accounting_name'] ?? null,
                'created_by' => Auth::id(),
            ]);

            $this->syncItems($dp, $validated['items'] ?? [], $validated['charges'] ?? []);
            $this->syncExchangeRate($dp, $validated['exchange_rate'] ?? null);

            return $dp;
        }));

        return response()->json([
            'success' => true,
            'message' => 'Direct purchase '.$directPurchase->dp_number.' berhasil dibuat.',
            'id' => $directPurchase->id,
            'dp_number' => $directPurchase->dp_number,
        ]);
    }

    public function show($id)
    {
        $directPurchase = DirectPurchase::with([
            'items.masterProduct',
            'items.goodsReceiptItems.goodsReceipt',
            'goodsReceipts.warehouse',
            'supplierBills.allocations.payment',
            'project',
            'supplier',
            'creator',
            'finalChecker',
        ])->findOrFail($id);

        return view('direct-purchase.show', [
            'directPurchase' => $directPurchase,
            'documents' => $this->documentList($directPurchase),
            // Asal item dari Material Request (project, divisi peminta, approver) — sama dengan Form Pengajuan Uang.
            'sources' => DirectPurchaseSources::for($directPurchase),
        ]);
    }

    public function edit($id)
    {
        $directPurchase = DirectPurchase::with(['items.masterProduct', 'project'])->findOrFail($id);

        if ($directPurchase->status !== DirectPurchase::STATUS_DRAFT) {
            return redirect()->route('direct-purchase.index')
                ->with('error', 'Hanya direct purchase berstatus Draft yang bisa diedit.');
        }

        return view('direct-purchase.form', [
            'directPurchase' => $directPurchase,
            'projects' => $this->projectOptions(),
            'charges' => $directPurchase->chargeItems()->map(fn ($item) => [
                'description' => $item->description,
                'amount' => $item->price,
            ])->values()->all(),
            'items' => $directPurchase->goodsItems()->map(fn ($item) => [
                'id' => $item->id,
                'master_product_id' => $item->master_product_id,
                'product_name' => $item->masterProduct?->name,
                'part_number' => $item->part_number,
                'description' => Quotation::renderDescription($item->description),
                'qty' => $item->qty,
                'unit' => $item->unit,
                'price' => $item->price,
                'currency' => $item->currency,
            ])->all(),
            'currencies' => Currency::formOptions(),
        ]);
    }

    /**
     * Form Pengajuan Uang ke Finance (format FM-HAS-KEU-01-01) dari Direct Purchase.
     * Project/Event & "Mengetahui" ditelusuri dari Material Request asal item
     * (lihat DirectPurchaseSources); bisa dicetak sebelum DP disetujui.
     */
    public function financeForm($id)
    {
        $directPurchase = DirectPurchase::with([
            'items.masterProduct', 'project.salesAchievements.salesPerson', 'supplier', 'creator.division',
        ])->findOrFail($id);

        $sources = DirectPurchaseSources::for($directPurchase);
        $rate = $directPurchase->currencyCode() === Currency::baseName() ? 1.0 : (float) $directPurchase->exchangeRate();

        return Pdf::loadView('direct-purchase.finance-form-pdf', compact('directPurchase', 'sources', 'rate'))
            ->setPaper('a4', 'portrait')
            ->stream('FormPengajuanUang-'.($directPurchase->dp_number ?: $directPurchase->id).'.pdf');
    }

    public function pdf($id)
    {
        $directPurchase = DirectPurchase::with([
            'items.masterProduct',
            'project',
            'supplier',
            'creator',
        ])->findOrFail($id);

        $currencyCode = $directPurchase->currencyCode();
        $currencySymbol = Currency::where('name', $currencyCode)->value('symbol') ?: $currencyCode;

        $pdf = Pdf::loadView('direct-purchase.pdf', compact('directPurchase', 'currencySymbol'))
            ->setPaper('a4', 'portrait');

        return $pdf->stream('DirectPurchase-'.($directPurchase->dp_number ?: $directPurchase->id).'.pdf');
    }

    public function update(Request $request, $id): JsonResponse
    {
        $directPurchase = DirectPurchase::findOrFail($id);

        if ($directPurchase->status !== DirectPurchase::STATUS_DRAFT) {
            return response()->json(['success' => false, 'message' => 'Hanya direct purchase berstatus Draft yang bisa diubah.'], 422);
        }

        $validated = $this->validateDirectPurchase($request);

        DB::transaction(function () use ($directPurchase, $validated) {
            $directPurchase->update([
                'supplier_name' => $validated['supplier_name'],
                'supplier_id' => $validated['supplier_id'] ?? null,
                'supplier_phone' => $validated['supplier_phone'] ?? null,
                'date' => $validated['date'] ?? null,
                'payment_term_days' => $validated['payment_term_days'],
                'ppn_percent' => $validated['ppn_percent'] ?? null,
                'purpose' => $validated['purpose'],
                'project_id' => $validated['purpose'] === DirectPurchase::PURPOSE_PROJECT ? $validated['project_id'] : null,
                'notes' => $validated['notes'] ?? null,
                'request_by_name' => $validated['request_by_name'] ?? null,
                'finance_name' => $validated['finance_name'] ?? null,
                'accounting_name' => $validated['accounting_name'] ?? null,
            ]);

            $this->syncItems($directPurchase, $validated['items'] ?? [], $validated['charges'] ?? []);
            $this->syncExchangeRate($directPurchase, $validated['exchange_rate'] ?? null);
        });

        return response()->json([
            'success' => true,
            'message' => 'Direct purchase berhasil diperbarui.',
        ]);
    }

    public function destroy($id): JsonResponse
    {
        $directPurchase = DirectPurchase::findOrFail($id);

        if ($directPurchase->status !== DirectPurchase::STATUS_DRAFT) {
            return response()->json(['success' => false, 'message' => 'Hanya direct purchase berstatus Draft yang bisa dihapus.'], 422);
        }

        $directPurchase->delete();

        return response()->json(['success' => true, 'message' => 'Direct purchase dihapus.']);
    }

    public function submit($id): JsonResponse
    {
        $directPurchase = DirectPurchase::findOrFail($id);

        if ($directPurchase->status !== DirectPurchase::STATUS_DRAFT) {
            return response()->json(['success' => false, 'message' => 'Hanya direct purchase berstatus Draft yang bisa di-submit.'], 422);
        }

        if ($directPurchase->items()->where('line_type', DirectPurchaseItem::TYPE_ITEM)->count() === 0) {
            return response()->json(['success' => false, 'message' => 'Tambahkan minimal satu item sebelum submit.'], 422);
        }

        $directPurchase->update(['status' => DirectPurchase::STATUS_WAITING_APPROVAL]);

        return response()->json(['success' => true, 'message' => 'Direct purchase dikirim untuk approval.']);
    }

    public function approve($id): JsonResponse
    {
        $directPurchase = DirectPurchase::findOrFail($id);

        if ($directPurchase->status !== DirectPurchase::STATUS_WAITING_APPROVAL) {
            return response()->json(['success' => false, 'message' => 'Direct purchase ini tidak sedang menunggu approval.'], 422);
        }

        $bill = DB::transaction(function () use ($directPurchase) {
            $directPurchase->update([
                'status' => DirectPurchase::STATUS_APPROVED,
                'final_checked_by' => Auth::id(),
                'approved_at' => now(),
            ]);

            return SupplierBill::createFromDirectPurchase($directPurchase, Auth::id());
        });

        return response()->json([
            'success' => true,
            'message' => 'Direct purchase disetujui.'.($bill ? ' Tagihan '.$bill->bill_number.' dibuat otomatis untuk pembayaran.' : ''),
        ]);
    }

    public function reject(Request $request, $id): JsonResponse
    {
        $directPurchase = DirectPurchase::findOrFail($id);

        if ($directPurchase->status !== DirectPurchase::STATUS_WAITING_APPROVAL) {
            return response()->json(['success' => false, 'message' => 'Direct purchase ini tidak sedang menunggu approval.'], 422);
        }

        $validated = $request->validate([
            'approval_note' => 'required|string',
        ]);

        $directPurchase->update([
            'status' => DirectPurchase::STATUS_REJECTED,
            'final_checked_by' => Auth::id(),
            'approval_note' => $validated['approval_note'],
            'rejected_at' => now(),
        ]);

        return response()->json(['success' => true, 'message' => 'Direct purchase ditolak.']);
    }

    /**
     * Acuan pembelian dari Material Request (pop-up "Add from Material Request").
     * Hanya acuan — baris DP tidak terhubung ke MR. Per branch, produk yang sama
     * digabung menjadi satu baris:
     *   need      = Σ sisa item MR Disetujui di branch ini
     *   available = stok bebas + stok milik project MR tsb di gudang branch ini
     *   on_order  = qty DP bertujuan Stok (belum ditolak) yang belum diterima
     *   suggested = ceil(max(0, need − available − on_order))
     */
    public function materialRequests(Request $request): JsonResponse
    {
        ['branches' => $branches, 'branch_id' => $branchId, 'divisions' => $divisions, 'division_id' => $divisionId, 'rows' => $rows] = $this->materialRequestReference($request);

        return response()->json([
            'success' => true,
            'branch_id' => $branchId,
            'branches' => $branches->map(fn (Branch $b) => ['id' => $b->id, 'name' => $b->name]),
            'division_id' => $divisionId,
            'divisions' => $divisions->map(fn ($d) => ['id' => $d->id, 'name' => $d->division_name]),
            'data' => $rows,
        ]);
    }

    /**
     * PDF acuan pembelian dari pop-up "Add from Material Request": daftar material
     * yang dibutuhkan satu branch (No, Code, Product, Remaining, In Stock).
     */
    public function materialRequestsPdf(Request $request)
    {
        ['branches' => $branches, 'branch_id' => $branchId, 'divisions' => $divisions, 'division_id' => $divisionId, 'rows' => $rows, 'requests' => $requests] = $this->materialRequestReference($request);

        return Pdf::loadView('direct-purchase.material-request-pdf', [
            'branch' => $branches->firstWhere('id', $branchId),
            'division' => $divisions->firstWhere('id', $divisionId),
            'rows' => $rows,
            'requestNumbers' => $requests->pluck('request_number')->sort()->values(),
            'printedBy' => Auth::user()->display_name,
        ])->setPaper('a4', 'portrait')->stream('MaterialRequest-PurchaseReference.pdf');
    }

    /**
     * PDF satu Material Request untuk bagian pembelian (link notifikasi "perlu dibeli").
     * Akses lewat hak baca Direct Purchase, tanpa batas branch MR — isi sama dengan
     * PDF di modul Material Request.
     */
    public function materialRequestPdf($id)
    {
        $mr = MaterialRequest::with([
            'project', 'branch', 'creator.division', 'approver.division', 'rejecter', 'closer',
            'items.masterProduct', 'items.handoverItems', 'handovers',
        ])->findOrFail($id);

        return Pdf::loadView('material-request.pdf', compact('mr'))
            ->setPaper('a4', 'portrait')
            ->stream('MaterialRequest-'.$mr->request_number.'.pdf');
    }

    /**
     * Data acuan pembelian dari Material Request Disetujui (dipakai pop-up & PDF).
     *
     * MR yang digabung dibatasi satu branch DAN satu divisi peminta (divisi pembuat MR),
     * sehingga satu DP hanya berisi kebutuhan satu divisi (dipakai Form Pengajuan Uang).
     *
     * @return array{branches: \Illuminate\Support\Collection, branch_id: ?int, divisions: \Illuminate\Support\Collection, division_id: ?int, rows: \Illuminate\Support\Collection, requests: \Illuminate\Support\Collection}
     */
    private function materialRequestReference(Request $request): array
    {
        $pending = MaterialRequest::visibleTo(Auth::user())
            ->where('status', MaterialRequest::STATUS_APPROVED)
            ->with(['branch:id,name', 'creator.division:id,division_name', 'items.handoverItems', 'items.masterProduct.currency'])
            ->get()
            ->filter(fn (MaterialRequest $mr) => $mr->remainingQty() > 0);

        $branches = $pending->pluck('branch')->filter()->unique('id')->sortBy('name')->values();
        $branchId = $request->integer('branch_id') ?: (Auth::user()->branch_id ?? $branches->first()?->id);
        $inBranch = $pending->where('branch_id', $branchId);

        $divisions = $inBranch->map(fn (MaterialRequest $mr) => $mr->creator?->division)->filter()->unique('id')->sortBy('division_name')->values();
        $divisionId = $request->integer('division_id') ?: null;
        if (! $divisions->contains('id', $divisionId)) {
            $userDivision = Auth::user()->division_id;
            $divisionId = $divisions->contains('id', $userDivision) ? $userDivision : $divisions->first()?->id;
        }
        $requests = $inBranch->filter(fn (MaterialRequest $mr) => (int) $mr->creator?->division_id === (int) $divisionId);

        $groups = $requests->flatMap(fn (MaterialRequest $mr) => $mr->items->map(fn (MaterialRequestItem $item) => [$mr, $item]))
            ->filter(fn ($pair) => $pair[1]->remainingQty() > 0)
            ->groupBy(fn ($pair) => $pair[1]->master_product_id);

        $productIds = $groups->keys()->all();
        $warehouseIds = $branchId ? DB::table('warehouses')->where('branch_id', $branchId)->pluck('id')->all() : [];
        $stocks = Stock::open()->whereIn('master_product_id', $productIds ?: [0])->whereIn('warehouse_id', $warehouseIds ?: [0])
            ->get(['master_product_id', 'project_id', 'qty'])->groupBy('master_product_id');
        $onOrder = DirectPurchaseItem::with('goodsReceiptItems.goodsReceipt')
            ->whereIn('master_product_id', $productIds ?: [0])
            ->whereHas('directPurchase', fn ($q) => $q->where('purpose', DirectPurchase::PURPOSE_STOCK)
                ->whereIn('status', [DirectPurchase::STATUS_DRAFT, DirectPurchase::STATUS_WAITING_APPROVAL, DirectPurchase::STATUS_APPROVED]))
            ->get()
            ->groupBy('master_product_id')
            ->map(fn ($items) => $items->sum(fn (DirectPurchaseItem $item) => $item->remainingReceiptQty()));
        $base = Currency::baseName();

        $rows = $groups->map(function ($pairs, $productId) use ($stocks, $onOrder, $base) {
            $product = $pairs->first()[1]->masterProduct;
            $projectIds = $pairs->map(fn ($pair) => (int) $pair[0]->project_id)->unique()->all();
            $need = round($pairs->sum(fn ($pair) => $pair[1]->remainingQty()), 4);
            $available = round(($stocks[$productId] ?? collect())
                ->filter(fn ($s) => $s->project_id === null || in_array((int) $s->project_id, $projectIds, true))
                ->sum('qty'), 4);
            $ordered = (float) ($onOrder[$productId] ?? 0);

            return [
                'id' => $product->id,
                'code' => $product->code,
                'name' => $product->name,
                'unit' => $product->unit,
                'description' => Quotation::renderDescription($product->description),
                'price' => (float) $product->purchase_price,
                'currency' => $product->currency && ! $product->currency->isBase() ? strtoupper($product->currency->name) : $base,
                'requests' => $pairs->map(fn ($pair) => $pair[0]->request_number)->unique()->values(),
                'need' => $need,
                'available' => $available,
                'on_order' => $ordered,
                'suggested' => (int) ceil(max(0, $need - $available - $ordered) - 0.00005),
            ];
        })->sortBy('code')->values();

        return ['branches' => $branches, 'branch_id' => $branchId, 'divisions' => $divisions, 'division_id' => $divisionId, 'rows' => $rows, 'requests' => $requests->values()];
    }

    /**
     * Katalog Master Product untuk picker "Tambah dari Katalog": pencarian,
     * filter divisi/kategori, paging (per_page maks 50), harga beli + mata uang.
     * Daftar pilihan filter ikut dikirim bila with_filters=1.
     */
    public function searchProducts(Request $request): JsonResponse
    {
        $q = trim((string) $request->input('q', ''));
        $category = trim((string) $request->input('category', ''));
        $divisionId = $request->integer('division_id');
        $perPage = min(max($request->integer('per_page', 15), 5), 50);
        $base = Currency::baseName();

        $products = MasterProduct::with(['currency', 'division'])
            ->active()
            ->when($q !== '', fn ($query) => $query->where(function ($builder) use ($q) {
                $builder->where('name', 'like', "%{$q}%")
                    ->orWhere('code', 'like', "%{$q}%")
                    ->orWhere('brand', 'like', "%{$q}%")
                    ->orWhere('category', 'like', "%{$q}%")
                    ->orWhere('description', 'like', "%{$q}%");
            }))
            ->when($category !== '', fn ($query) => $query->where('category', $category))
            ->when($divisionId, fn ($query) => $query->where('division_id', $divisionId))
            ->orderBy('name')
            ->paginate($perPage, ['id', 'name', 'code', 'brand', 'category', 'unit', 'description', 'purchase_price', 'currency_id', 'division_id']);

        $response = [
            'success' => true,
            'data' => collect($products->items())->map(fn (MasterProduct $product) => [
                'id' => $product->id,
                'code' => $product->code,
                'name' => $product->name,
                'brand' => $product->brand,
                'category' => $product->category,
                'unit' => $product->unit,
                'description' => Quotation::renderDescription($product->description),
                'division_name' => $product->division?->division_name,
                'price' => (float) $product->purchase_price,
                'currency' => $product->currency && ! $product->currency->isBase() ? strtoupper($product->currency->name) : $base,
            ])->values(),
            'meta' => [
                'page' => $products->currentPage(),
                'per_page' => $products->perPage(),
                'total' => $products->total(),
                'last_page' => $products->lastPage(),
                'from' => $products->firstItem(),
                'to' => $products->lastItem(),
            ],
        ];

        if ($request->boolean('with_filters')) {
            $active = MasterProduct::active();
            $response['filters'] = [
                'categories' => (clone $active)->whereNotNull('category')->where('category', '!=', '')
                    ->distinct()->orderBy('category')->pluck('category')->values(),
                'divisions' => Division::whereIn('id', (clone $active)->whereNotNull('division_id')->distinct()->pluck('division_id'))
                    ->orderBy('division_name')->get(['id', 'division_name'])
                    ->map(fn ($d) => ['id' => $d->id, 'name' => $d->division_name])->values(),
            ];
        }

        return response()->json($response);
    }

    /**
     * Kurs DP ditetapkan saat DP dibuat / diubah (Draft), sama seperti PO: valas = isian
     * form, default kurs master; mata uang dasar -> NULL. Penerimaan barang memakai kurs ini.
     */
    private function syncExchangeRate(DirectPurchase $dp, $rate): void
    {
        $code = $dp->load('items')->currencyCode();
        $foreign = $code !== Currency::baseName();

        $dp->update(['exchange_rate' => $foreign ? round((float) ($rate ?: Currency::rateOf($code)), 6) : null]);
    }

    private function validateDirectPurchase(Request $request): array
    {
        $validated = $request->validate([
            'supplier_name' => 'required|string|max:200',
            'supplier_id' => 'nullable|integer|exists:suppliers,id',
            'supplier_phone' => 'nullable|string|max:50',
            'date' => 'nullable|date',
            'payment_term_days' => 'nullable|integer|min:0|max:365',
            'ppn_percent' => 'nullable|numeric|min:0|max:100',
            'exchange_rate' => 'nullable|numeric|gt:0',
            'purpose' => 'required|in:'.implode(',', array_keys(DirectPurchase::PURPOSE_LABELS)),
            'project_id' => 'required_if:purpose,'.DirectPurchase::PURPOSE_PROJECT.'|nullable|integer|exists:projects,id',
            'notes' => 'nullable|string',
            'request_by_name' => 'nullable|string|max:150',
            'finance_name' => 'nullable|string|max:150',
            'accounting_name' => 'nullable|string|max:150',
            'items' => 'nullable|array',
            'items.*.master_product_id' => 'required|integer|exists:master_products,id',
            'items.*.part_number' => 'nullable|string|max:100',
            'items.*.description' => 'nullable|string',
            'items.*.qty' => 'nullable|integer|min:0',
            'items.*.unit' => 'nullable|string|max:50',
            'items.*.price' => 'nullable|numeric|min:0',
            'items.*.currency' => 'nullable|string|max:10',
            // Biaya lain (ongkos kirim, admin, dsb.): ikut total & PPN, tidak ke Goods Receipt.
            'charges' => 'nullable|array',
            'charges.*.description' => 'required|string|max:255',
            'charges.*.amount' => 'required|numeric|min:0',
        ], [
            'charges.*.description.required' => 'Setiap biaya lain wajib diberi keterangan.',
            'charges.*.amount.required' => 'Setiap biaya lain wajib diisi nominalnya.',
            'project_id.required_if' => 'Pilih project untuk pembelian bertujuan project.',
            'items.*.master_product_id.required' => 'Setiap item wajib terhubung master produk. Pilih produk dari katalog.',
        ]);

        // Termin bayar (hari) = dasar jatuh tempo tagihan; kosong -> termin supplier (DP umumnya 0 = tunai).
        $validated['payment_term_days'] ??= isset($validated['supplier_id'])
            ? Supplier::whereKey($validated['supplier_id'])->value('payment_term_days')
            : null;

        return $validated;
    }

    /**
     * Project aktif untuk pilihan tujuan "Untuk Project".
     */
    private function projectOptions()
    {
        return Project::where('status', Project::STATUS_ACTIVE)->orderByDesc('id')
            ->get(['id', 'project_number', 'project_name'])
            ->map(fn (Project $p) => ['id' => $p->id, 'text' => $p->project_number.' — '.$p->project_name])
            ->values();
    }

    /**
     * Buat dokumen dengan nomor otomatis; unique dp_number menolak duplikat
     * race, dicoba ulang dengan nomor berikutnya.
     */
    private function createWithNumber(callable $create, int $attempts = 3): DirectPurchase
    {
        for ($i = 1; ; $i++) {
            try {
                return $create();
            } catch (QueryException $e) {
                $duplicateNumber = str_contains($e->getMessage(), 'dp_number');
                if (! $duplicateNumber || $i >= $attempts) {
                    throw $e;
                }
            }
        }
    }

    /**
     * Simpan item flat (tanpa hierarki). Item berdiri sendiri, tidak menunjuk
     * Permintaan Barang. Harga: bila ada master_product_id dan harga belum
     * dikirim, diisi dari harga beli master. Satu dokumen satu mata uang.
     */
    private function syncItems(DirectPurchase $directPurchase, array $items, array $charges = []): void
    {
        $items = array_values($items);
        $charges = array_values($charges);

        if (empty($items) && empty($charges)) {
            $directPurchase->items()->delete();

            return;
        }

        $productIds = collect($items)->pluck('master_product_id')->filter()->unique()->values();
        $products = MasterProduct::with('currency')
            ->whereIn('id', $productIds)
            ->get(['id', 'purchase_price', 'currency_id', 'unit'])
            ->keyBy('id');
        $baseCurrency = Currency::baseName();

        $now = now();
        $payload = [];

        foreach ($items as $i => $item) {
            $productId = $item['master_product_id'] ?? null;
            $product = $productId ? $products->get($productId) : null;

            $rawPrice = $item['price'] ?? null;
            $hasPrice = $rawPrice !== null && $rawPrice !== '';
            $price = $hasPrice ? round((float) $rawPrice, 2) : ($product ? round((float) $product->purchase_price, 2) : null);

            $currency = ($item['currency'] ?? '') !== '' ? strtoupper($item['currency']) : null;
            if (! $currency && $product) {
                $currency = $product->currency && ! $product->currency->isBase()
                    ? strtoupper($product->currency->name)
                    : $baseCurrency;
            }
            if (! $currency) {
                $currency = $baseCurrency;
            }

            $payload[] = [
                'direct_purchase_id' => $directPurchase->id,
                'line_type' => DirectPurchaseItem::TYPE_ITEM,
                'master_product_id' => $item['master_product_id'] ?? null,
                'part_number' => $item['part_number'] ?? null,
                'description' => Quotation::sanitizeDescription($item['description'] ?? ''),
                'qty' => isset($item['qty']) && $item['qty'] !== '' ? (int) $item['qty'] : null,
                // Satuan diisi user; kosong -> satuan bawaan master produk.
                'unit' => trim((string) ($item['unit'] ?? '')) ?: $product?->unit,
                'currency' => $currency,
                'price' => $price,
                'sort_order' => $i + 1,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        // Biaya lain: satu baris = keterangan + nominal (qty 1), mata uang mengikuti barang.
        $docCurrency = collect($payload)->pluck('currency')->filter()->first() ?? $baseCurrency;
        foreach ($charges as $j => $charge) {
            $payload[] = [
                'direct_purchase_id' => $directPurchase->id,
                'line_type' => DirectPurchaseItem::TYPE_CHARGE,
                'master_product_id' => null,
                'part_number' => null,
                'description' => trim(strip_tags((string) ($charge['description'] ?? ''))),
                'qty' => 1,
                'unit' => null,
                'currency' => $docCurrency,
                'price' => round((float) ($charge['amount'] ?? 0), 2),
                'sort_order' => count($items) + $j + 1,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        $currencies = collect($payload)->pluck('currency')->filter()->unique()->values();
        if ($currencies->count() > 1) {
            abort(response()->json([
                'success' => false,
                'message' => 'Semua item dalam satu direct purchase harus memakai mata uang yang sama. Ditemukan: '.$currencies->implode(', ').'. Pisahkan ke dokumen berbeda.',
            ], 422));
        }

        $directPurchase->items()->delete();

        DirectPurchaseItem::insert($payload);
    }

    protected function documentOwner($id): Model
    {
        return DirectPurchase::findOrFail($id);
    }

    protected function documentRoutePrefix(): string
    {
        return 'direct-purchase';
    }

    protected function documentModuleCode(): string
    {
        return 'MOD_DIRECT_PURCHASE';
    }
}
