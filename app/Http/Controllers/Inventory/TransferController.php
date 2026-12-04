<?php

namespace App\Http\Controllers\Inventory;

use App\Http\Controllers\Controller;
use App\Models\Location;
use App\Models\Product;
use App\Models\StockTransfer;
use App\Services\StockService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TransferController extends Controller
{
    public function __construct(protected StockService $stockService) {}

    // Menampilkan daftar transfer sesuai periode, lokasi, barang, dan pencarian.
    public function index(Request $request)
    {
        ['from'=>$from, 'to'=>$to] = \App\Support\MonthlyDateRange::fromRequest($request);
        $filters = $request->validate([
            'from_location_id' => ['nullable', 'integer', 'exists:locations,id'],
            'to_location_id' => ['nullable', 'integer', 'exists:locations,id'],
        ]);
        $query = StockTransfer::with(['items.product.buyUnit', 'items.product.retailUnit', 'items.product.productUnits.unit', 'items.productUnit.unit', 'fromLocation', 'toLocation', 'createdBy']);
        $query->when($filters['from_location_id'] ?? null, fn ($query, $id) => $query->where('from_location_id', $id))
            ->when($filters['to_location_id'] ?? null, fn ($query, $id) => $query->where('to_location_id', $id));

        if ($from) {
            $query->whereDate('transfer_date', '>=', $from);
        }
        if ($to) {
            $query->whereDate('transfer_date', '<=', $to);
        }
        if ($request->filled('product_id')) {
            $query->whereHas('items', fn ($q) => $q->where('product_id', $request->product_id));
        }
        // Pencarian dapat mencocokkan nomor, catatan, barang, lokasi, atau pencatat.
        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('transfer_number', 'like', "%{$search}%")
                    ->orWhere('notes', 'like', "%{$search}%")
                    ->orWhereHas('items.product', fn ($productQuery) => $productQuery->where('name', 'like', "%{$search}%"))
                    ->orWhereHas('fromLocation', fn ($locationQuery) => $locationQuery->where('name', 'like', "%{$search}%"))
                    ->orWhereHas('toLocation', fn ($locationQuery) => $locationQuery->where('name', 'like', "%{$search}%"))
                    ->orWhereHas('createdBy', fn ($userQuery) => $userQuery->where('name', 'like', "%{$search}%"));
            });
        }

        $transfers = $query->latest()->latest('id')->paginate(25)->withQueryString()->appends(['from'=>$from ?? '', 'to'=>$to ?? '']);
        $products  = Product::orderBy('name')->get();
        $locations = Location::orderBy('name')->get();

        return view('inventory.transfers.index', compact('transfers', 'products', 'locations', 'from', 'to'));
    }

    // Menyiapkan lokasi dan barang aktif untuk form transfer baru.
    public function create()
    {
        $locations  = Location::orderBy('name')->get();
        $products   = Product::with(['buyUnit', 'retailUnit', 'stocks.location', 'stockBatches', 'category', 'productUnits.unit'])
            ->active()
            ->orderBy('name')->get();

        // Menyusun data satuan dan stok per lokasi agar dapat digunakan JavaScript form.
        $productsJson = $products->map(function($p) {
            return [
                'id'                => $p->id,
                'name'              => $p->name,
                'barcode'           => $p->barcode,
                'category_id'       => $p->category_id,
                'category_name'     => optional($p->category)->name ?? 'Tanpa Kategori',
                'can_retail'        => $p->can_retail,
                'is_expirable'      => (bool) $p->is_expirable,
                'conversion_factor' => (float) $p->conversion_factor,
                'unit_name_buy'     => $p->buyUnit->name,
                'unit_name_retail'  => optional($p->retailUnit)->name,
                'unit_name_stored'  => $p->can_retail
                    ? (optional($p->retailUnit)->name ?? $p->buyUnit->name)
                    : $p->buyUnit->name,
                'product_units' => $p->productUnits
                    ->sortByDesc('conversion_to_base')
                    ->map(fn ($productUnit) => [
                        'id' => $productUnit->id,
                        'name' => $productUnit->unit->name,
                        'conversion_to_base' => (float) $productUnit->conversion_to_base,
                        'is_base_unit' => $productUnit->is_base_unit,
                    ])
                    ->values()
                    ->all(),
                'stocks'    => $p->stocks->map(function($s) use ($p) {
                    $sellableQuantity = $p->is_expirable
                        ? $p->stockBatches
                            ->where('location_id', $s->location_id)
                            ->filter(fn ($batch) => (float) $batch->quantity_remaining > 0 && (! $batch->expired_date || $batch->expired_date->gte(today())))
                            ->sum(fn ($batch) => (float) $batch->quantity_remaining)
                        : (float) $s->quantity;

                    return [
                        'location_id' => $s->location_id,
                        'quantity'    => (float) $s->quantity,
                        'sellable_quantity' => (float) $sellableQuantity,
                        'batches' => $p->is_expirable ? $p->sellableBatchPreview($s->location_id) : [],
                    ];
                })->values()->toArray(),
            ];
        })->values()->toArray();

        return view('inventory.transfers.form', compact('locations', 'products', 'productsJson'));
    }

    // Memeriksa isian form, menyimpan transfer, dan memindahkan stok setiap barang.
    public function store(Request $request)
    {
        $data = $request->validate([
            'items' => 'required|array|min:1|max:100',
            'items.*.product_id' => 'required|integer|distinct|exists:products,id,is_active,1',
            'items.*.quantity' => 'required|numeric|min:0.01',
            'items.*.product_unit_id' => 'required|integer|exists:product_units,id',
            'items.*.batches' => 'nullable|array|max:100',
            'items.*.batches.*.stock_batch_id' => 'required|integer|distinct',
            'items.*.batches.*.quantity' => 'required|numeric|min:0',
            'items.*.from_location_id' => 'prohibited',
            'items.*.to_location_id' => 'prohibited',
            'from_location_id' => 'required|exists:locations,id',
            'to_location_id'   => 'required|exists:locations,id|different:from_location_id',
            'transfer_date'    => 'required|date',
            'notes'            => 'nullable|string|max:500',
        ], [
            'to_location_id.different' => 'Lokasi tujuan harus berbeda dari lokasi asal.',
            'items.required' => 'Tambahkan minimal satu barang untuk ditransfer.',
            'items.*.product_id.distinct' => 'Barang yang sama hanya boleh ditambahkan satu kali.',
            'items.*.batches.*.stock_batch_id.distinct' => 'Batch yang sama hanya boleh dipilih satu kali.',
            'items.*.from_location_id.prohibited' => 'Semua barang harus memakai lokasi asal pada informasi transfer.',
            'items.*.to_location_id.prohibited' => 'Semua barang harus memakai lokasi tujuan pada informasi transfer.',
        ]);

        // Memastikan satuan yang dikirim benar-benar milik barang pada setiap rincian.
        $products = Product::with('productUnits')->whereIn('id', array_column($data['items'], 'product_id'))->get()->keyBy('id');
        foreach ($data['items'] as $index => $item) {
            if (! $products[$item['product_id']]->productUnits->firstWhere('id', (int) $item['product_unit_id'])) {
                throw ValidationException::withMessages([
                    "items.{$index}.product_unit_id" => 'Satuan transfer tidak sesuai dengan barang yang dipilih.',
                ]);
            }
        }

        // Jika salah satu barang gagal dipindahkan, seluruh perubahan transfer dibatalkan.
        DB::transaction(function () use ($data, $products) {
            $from = Location::findOrFail($data['from_location_id']);
            $to = Location::findOrFail($data['to_location_id']);
            $first = $data['items'][array_key_first($data['items'])];
            $firstUnit = $products[$first['product_id']]->productUnits->firstWhere('id', (int) $first['product_unit_id']);

            // Menyimpan barang pertama pada kolom lama agar bagian program lama tetap dapat membacanya.
            $transfer = StockTransfer::create([
                'transfer_number'  => StockTransfer::generateTransferNumber(),
                'product_id'       => $first['product_id'],
                'product_unit_id'  => $firstUnit->id,
                'from_location_id' => $from->id,
                'to_location_id'   => $to->id,
                'quantity'         => (float) $first['quantity'] * (float) $firstUnit->conversion_to_base,
                'transfer_date'    => $data['transfer_date'],
                'notes'            => $data['notes'] ?? null,
                'created_by'       => auth()->id(),
            ]);

            foreach ($data['items'] as $index => $item) {
                $product = $products[$item['product_id']];
                $unit = $product->productUnits->firstWhere('id', (int) $item['product_unit_id']);
                // Mengubah jumlah pilihan pengguna menjadi satuan dasar sebelum memindahkan stok.
                $quantity = (float) $item['quantity'] * (float) $unit->conversion_to_base;
                // Batch pilihan petugas diisi dalam satuan transfer lalu diubah ke satuan dasar; jika kosong, sistem memakai urutan FEFO.
                $batchSelection = $product->is_expirable
                    ? collect($item['batches'] ?? [])->filter(fn ($batch) => (float) $batch['quantity'] > 0)
                        ->mapWithKeys(fn ($batch) => [(int) $batch['stock_batch_id'] => (float) $batch['quantity'] * (float) $unit->conversion_to_base])->all()
                    : [];
                $transferItem = $transfer->items()->create([
                    'product_id' => $product->id,
                    'product_unit_id' => $unit->id,
                    'quantity' => $quantity,
                    'batch_selection' => $product->is_expirable ? ($batchSelection ? 'manual' : 'fefo') : null,
                ]);
                // Memindahkan stok dan menyimpan rincian batch yang digunakan jika barang berkedaluwarsa.
                try {
                    $expiryDetails = $this->stockService->transferStock($product, $from, $to, $quantity, $transfer, $transfer->transfer_date, $transfer->transfer_number, $batchSelection);
                    $transferItem->update(['expiry_details' => $expiryDetails]);
                } catch (\Exception $exception) {
                    // Meneruskan kesalahan database atau menampilkan pesan kegagalan pada jumlah barang.
                    if ($exception instanceof \Illuminate\Database\QueryException) {
                        throw $exception;
                    }
                    throw ValidationException::withMessages(["items.{$index}.quantity" => $exception->getMessage()]);
                }
            }
        });

        return redirect()->route('inventory.transfers.index')
                         ->with('success', 'Transfer stok berhasil dicatat.');
    }

    // Mengirim stok terbaru barang terpilih pada lokasi asal untuk pemeriksaan form.
    public function availability(Request $request)
    {
        $data = $request->validate([
            'from_location_id' => 'required|integer|exists:locations,id',
            'product_ids' => 'required|array|min:1|max:100',
            'product_ids.*' => 'required|integer|distinct|exists:products,id,is_active,1',
        ]);
        $products = Product::with(['stocks', 'stockBatches'])->whereIn('id', $data['product_ids'])->get();
        return response()->json([
            'from_location_id' => (int) $data['from_location_id'],
            'products' => $products->map(function ($product) use ($data) {
                $availability = $product->stockAvailability((int) $data['from_location_id']);
                return ['id'=>$product->id, 'quantity'=>$availability['physical'], 'sellable_quantity'=>$availability['sellable'],
                    'batches'=>$product->is_expirable ? $product->sellableBatchPreview((int) $data['from_location_id']) : []];
            })->values(),
        ])->header('Cache-Control', 'no-store, private');
    }


    // Menampilkan satu dokumen transfer dan rincian barang sesuai pencarian.
    public function show(Request $request, StockTransfer $transfer)
    {
        $filters = $request->validate(['q'=>'nullable|string|max:150']);
        $search = trim($filters['q'] ?? '');
        // Menghitung seluruh barang dalam transfer untuk ditampilkan pada informasi dokumen.
        $transfer->load(['fromLocation', 'toLocation', 'createdBy'])->loadCount('items');
        $items = $transfer->items()->with(['product.buyUnit', 'product.retailUnit', 'product.productUnits.unit', 'productUnit.unit'])
            ->when($search !== '', fn ($query) => $query->whereHas('product', fn ($products) => $products->where('name', 'like', '%'.$search.'%')))
            ->orderBy('id')->paginate(25)->withQueryString();
        return view('inventory.transfers.show', compact('transfer', 'items', 'search'));
    }

    // Transfer tidak bisa diedit/dihapus
    public function edit(StockTransfer $transfer)
    {
        return back()->with('error', 'Transfer tidak bisa diedit.');
    }

    // Menolak perubahan transfer yang sudah tercatat.
    public function update(Request $request, StockTransfer $transfer)
    {
        return back()->with('error', 'Transfer tidak bisa diedit.');
    }

    // Menolak penghapusan transfer agar catatan perpindahan stok tetap utuh.
    public function destroy(StockTransfer $transfer)
    {
        return back()->with('error', 'Transfer tidak bisa dihapus untuk menjaga integritas stok.');
    }
}
