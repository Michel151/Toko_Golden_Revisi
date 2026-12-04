<?php

namespace App\Http\Controllers\Purchase;

use App\Http\Controllers\Controller;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\Supplier;
use App\Exports\PurchaseOrderExport;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Barryvdh\DomPDF\Facade\Pdf;
use Maatwebsite\Excel\Facades\Excel;

class PurchaseOrderController extends Controller
{
    // Menampilkan daftar PO dan ringkasannya sesuai filter pengguna.
    public function index(Request $request)
    {
        ['from'=>$from, 'to'=>$to] = \App\Support\MonthlyDateRange::fromRequest($request);
        $query = PurchaseOrder::with(['supplier', 'createdBy', 'items'])
            ->withSum(['payments as paid_total' => fn ($payments) => $payments->whereNull('voided_at')], 'amount');

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }
        if ($request->filled('supplier_id')) {
            $query->where('supplier_id', $request->supplier_id);
        }
        if ($from) {
            $query->whereDate('order_date', '>=', $from);
        }
        if ($to) {
            $query->whereDate('order_date', '<=', $to);
        }

        // Menghitung ringkasan dari seluruh hasil filter sebelum daftar dibagi per halaman.
        $summaryOrders = (clone $query)->get();
        $totalOrderValue = $summaryOrders->whereNotIn('status', ['draft', 'cancelled'])->sum(fn ($order) => $order->totalValue());
        $draftCount = $summaryOrders->where('status', 'draft')->count();
        $cancelledCount = $summaryOrders->where('status', 'cancelled')->count();
        $pendingCount = $summaryOrders->where('status', 'pending')->count();
        $partialCount = $summaryOrders->where('status', 'partial')->count();
        $completedCount = $summaryOrders->where('status', 'completed')->count();
        $orders    = $query->latest('order_date')->latest('created_at')->latest('id')->paginate(25)->withQueryString()
            ->appends(['from'=>$from ?? '', 'to'=>$to ?? '']);
        $suppliers = Supplier::orderBy('name')->get();

        return view('purchase.orders.index', compact(
            'orders', 'suppliers', 'totalOrderValue', 'pendingCount',
            'partialCount', 'completedCount', 'draftCount', 'cancelledCount', 'from', 'to'
        ));
    }

    // Menyiapkan supplier dan barang untuk form PO baru.
    public function create(Request $request)
    {
        $request->validate(['product_id' => 'nullable|integer|exists:products,id,is_active,1']);
        $notificationProduct = $request->filled('product_id') ? \App\Models\Product::with('suppliers')->findOrFail($request->integer('product_id')) : null;
        $suppliers = Supplier::when($notificationProduct, fn ($query) => $query->whereHas('products', fn ($products) => $products->where('products.id', $notificationProduct->id)))->orderBy('name')->get();
        $selectedSupplierId = old('supplier_id', $notificationProduct && $suppliers->count() === 1 ? $suppliers->first()->id : null);
        $products = $selectedSupplierId
            ? Supplier::with(['products' => fn ($query) => $query->where('products.is_active', true)->with(['buyUnit', 'productUnits.unit'])])->find($selectedSupplierId)?->products ?? collect()
            : collect();
        $supplierProductsJson = $this->supplierProductsJson();
        $productComparisonsJson = $this->productComparisonsJson();

        return view('purchase.orders.form', compact('suppliers', 'products', 'supplierProductsJson', 'productComparisonsJson', 'notificationProduct', 'selectedSupplierId'));
    }

    // Memvalidasi dan menyimpan PO baru, lalu mengonfirmasinya jika diminta.
    public function store(Request $request)
    {
        $this->normalizeItemPrices($request);

        $validated = $request->validate([
            'intent' => 'sometimes|required|in:draft,confirm',
            'supplier_id' => 'required|exists:suppliers,id',
            'order_date'  => 'required|date',
            'items'       => 'required|array|min:1',
            'items.*.product_id'       => 'required|exists:products,id,is_active,1',
            'items.*.product_unit_id'  => 'required|exists:product_units,id',
            'items.*.quantity_ordered' => 'required|numeric|min:0.01',
            'items.*.buy_price'        => 'required|numeric|min:0',
        ]);

        if (! $this->itemsBelongToSupplier((int) $validated['supplier_id'], $validated['items'])) {
            return back()
                ->withErrors(['items' => 'Daftar barang hanya boleh berisi barang dari supplier yang dipilih.'])
                ->withInput();
        }

        if (! $this->unitsBelongToProducts($validated['items'])) {
            return back()
                ->withErrors(['items' => 'Satuan beli harus sesuai dengan barang yang dipilih.'])
                ->withInput();
        }

        if (($validated['intent'] ?? 'draft') === 'confirm') abort_unless(auth()->user()->canAccessRoute('purchase.orders.confirm'), 403);
        // Menyimpan dokumen dan rincian dalam satu transaksi agar tidak tersimpan sebagian.
        $po = DB::transaction(function () use ($validated) {
            $po = PurchaseOrder::create([
                'po_number'   => PurchaseOrder::generatePoNumber(),
                'supplier_id' => $validated['supplier_id'],
                'order_date'  => $validated['order_date'],
                'status'      => 'draft',
                'created_by'  => auth()->id(),
            ]);

            foreach ($validated['items'] as $item) {
                if (empty($item['product_id'])) continue;
                PurchaseOrderItem::create([
                    'purchase_order_id' => $po->id,
                    'product_id'        => $item['product_id'],
                    'product_unit_id'   => $item['product_unit_id'],
                    'quantity_ordered'  => $item['quantity_ordered'],
                    'quantity_received' => 0,
                    'buy_price'         => $item['buy_price'],
                ]);

            }
            if (($validated['intent'] ?? 'draft') === 'confirm') app(\App\Services\PurchaseOrderLifecycleService::class)->confirm($po, auth()->user());
            return $po;
        });

        return redirect()->route('purchase.orders.show', $po)
                         ->with('success', $po->fresh()->status === 'draft' ? 'Draf PO berhasil disimpan.' : 'PO berhasil dikonfirmasi dan siap untuk penerimaan barang.');
    }


    // Menampilkan rincian PO, penerimaan, dan pesanan penggantinya.
    public function show(PurchaseOrder $order)
    {
        $order->load(['supplier', 'createdBy', 'confirmedBy', 'cancelledBy', 'closedBy', 'items.product.buyUnit', 'items.productUnit.unit', 'receipts.items.location', 'receipts.receivedBy', 'replacementOrders', 'rootOrder',
            'payments' => fn ($query) => $query->with(['createdBy', 'voidedBy'])->latest('payment_date')->latest('id')]);
        return view('purchase.orders.show', compact('order'));
    }

    // Menyiapkan form perubahan untuk PO yang masih boleh diedit.
    public function edit(PurchaseOrder $order)
    {
        if (! $order->canModify()) {
            return back()->with('error', 'PO yang sudah diproses tidak bisa diedit.');
        }
        $order->load('items.product.productUnits.unit');
        $suppliers = Supplier::orderBy('name')->get();
        $selectedSupplierId = old('supplier_id', $order->supplier_id);
        $products = Supplier::with(['products' => fn ($query) => $query->where('products.is_active', true)->with(['buyUnit', 'productUnits.unit'])])->find($selectedSupplierId)?->products ?? collect();
        $supplierProductsJson = $this->supplierProductsJson();
        $productComparisonsJson = $this->productComparisonsJson();

        return view('purchase.orders.form', compact('order', 'suppliers', 'products', 'supplierProductsJson', 'productComparisonsJson'));
    }

    // Memperbarui identitas dan seluruh rincian barang pada draf PO.
    public function update(Request $request, PurchaseOrder $order)
    {
        if (! $order->canModify()) {
            return back()->with('error', 'PO yang sudah diproses tidak bisa diedit.');
        }

        $this->normalizeItemPrices($request);

        $validated = $request->validate([
            'intent' => 'sometimes|required|in:draft,confirm',
            'supplier_id' => 'required|exists:suppliers,id',
            'order_date'  => 'required|date',
            'items'       => 'required|array|min:1',
            'items.*.product_id'       => 'required|exists:products,id,is_active,1',
            'items.*.product_unit_id'  => 'required|exists:product_units,id',
            'items.*.quantity_ordered' => 'required|numeric|min:0.01',
            'items.*.buy_price'        => 'required|numeric|min:0',
        ]);

        if (! $this->itemsBelongToSupplier((int) $validated['supplier_id'], $validated['items'])) {
            return back()
                ->withErrors(['items' => 'Daftar barang hanya boleh berisi barang dari supplier yang dipilih.'])
                ->withInput();
        }

        if (! $this->unitsBelongToProducts($validated['items'])) {
            return back()
                ->withErrors(['items' => 'Satuan beli harus sesuai dengan barang yang dipilih.'])
                ->withInput();
        }

        if (($validated['intent'] ?? 'draft') === 'confirm') abort_unless(auth()->user()->canAccessRoute('purchase.orders.confirm'), 403);
        DB::transaction(function () use ($validated, $order) {
            $order = PurchaseOrder::lockForUpdate()->findOrFail($order->id);
            abort_unless($order->canModify(), 409, 'PO sudah diproses dan tidak dapat diubah.');
            $order->update([
                'supplier_id' => $validated['supplier_id'],
                'order_date'  => $validated['order_date'],
            ]);

            // Mengganti seluruh rincian draf dengan baris terbaru yang dikirim dari form.
            $order->items()->delete();

            foreach ($validated['items'] as $item) {
                if (empty($item['product_id'])) continue;
                PurchaseOrderItem::create([
                    'purchase_order_id' => $order->id,
                    'product_id'        => $item['product_id'],
                    'product_unit_id'   => $item['product_unit_id'],
                    'quantity_ordered'  => $item['quantity_ordered'],
                    'quantity_received' => 0,
                    'buy_price'         => $item['buy_price'],
                ]);

            }
            if (($validated['intent'] ?? 'draft') === 'confirm') app(\App\Services\PurchaseOrderLifecycleService::class)->confirm($order, auth()->user());
        });

        return redirect()->route('purchase.orders.show', $order)
                         ->with('success', 'Purchase Order berhasil diperbarui.');
    }

    // Meneruskan permintaan ke pembatalan PO agar riwayat dokumen tetap tersimpan.
    public function destroy(PurchaseOrder $order)
    {
        if (!$order->canCancel()) return back()->with('error', 'PO yang sudah diproses tidak dapat dibatalkan.');
        return $this->cancel(request(), $order);
    }

    // Meminta service mengonfirmasi PO agar dapat diproses penerimaan.
    public function confirm(PurchaseOrder $order)
    {
        app(\App\Services\PurchaseOrderLifecycleService::class)->confirm($order, auth()->user());
        return back()->with('success', 'PO berhasil dikonfirmasi. Rincian PO sudah dikunci.');
    }

    // Memvalidasi alasan, lalu meminta service membatalkan PO.
    public function cancel(Request $request, PurchaseOrder $order)
    {
        $data = $request->validate(['reason'=>'required|string|max:2000']);
        app(\App\Services\PurchaseOrderLifecycleService::class)->cancel($order, auth()->user(), $data['reason']);
        return redirect()->route('purchase.orders.show', $order)->with('success', 'PO dibatalkan. Dokumen dan riwayat tetap tersimpan.');
    }

    // Memvalidasi alasan, lalu menutup sisa pesanan yang tidak dilanjutkan.
    public function closeRemainder(Request $request, PurchaseOrder $order)
    {
        $data = $request->validate(['reason'=>'required|string|max:2000']);
        app(\App\Services\PurchaseOrderLifecycleService::class)->closeRemainder($order, auth()->user(), $data['reason']);
        return redirect()->route('purchase.orders.show', $order)->with('success', 'Sisa pesanan ditutup. Penerimaan yang sudah tercatat tetap dipertahankan.');
    }

    // Membuat tampilan PDF dari dokumen PO.
    public function generatePdf(PurchaseOrder $order)
    {
        $order->load(['supplier', 'createdBy', 'rootOrder', 'items.product.buyUnit', 'items.productUnit.unit']);
        $pdf = Pdf::loadView('purchase.orders.pdf', compact('order'))
                  ->setPaper('a4', 'portrait');
        return $pdf->stream(str_replace('/', '-', $order->po_number).'.pdf');
    }

    // Mengunduh rincian PO dalam file Excel.
    public function generateExcel(PurchaseOrder $order)
    {
        $order->load(['supplier', 'createdBy', 'rootOrder', 'items.product.buyUnit', 'items.productUnit.unit']);

        return Excel::download(
            new PurchaseOrderExport($order),
            str_replace('/', '-', $order->po_number).'.xlsx'
        );
    }

    // Mengirim daftar barang aktif dan satuannya dari satu supplier dalam bentuk JSON.
    public function productsBySupplier(Supplier $supplier)
    {
        return response()->json($supplier->products()
            ->where('products.is_active', true)
            ->with(['buyUnit', 'productUnits.unit', 'defaultPurchaseUnit.unit'])
            ->orderBy('name')
            ->get()
            ->map(fn ($product) => app(\App\Services\PurchasePriceService::class)->supplierProduct($product))
            ->values()); 
    }

    // Menyiapkan pilihan barang dan harga setiap supplier untuk form PO.
    private function supplierProductsJson(): array
    {
        return Supplier::with(['products' => fn ($query) => $query->where('products.is_active', true)->with(['buyUnit', 'productUnits.unit', 'defaultPurchaseUnit.unit'])])
            ->get()
            ->mapWithKeys(fn ($supplier) => [
                $supplier->id => $supplier->products
                    ->sortBy('name')
                    ->map(fn ($product) => app(\App\Services\PurchasePriceService::class)->supplierProduct($product))
                    ->values()
                    ->all(),
            ])
            ->all();
    }

    // Menyiapkan perbandingan harga supplier untuk setiap barang aktif, dipakai panel "cari barang dulu" di form PO.
    private function productComparisonsJson(): array
    {
        $prices = app(\App\Services\PurchasePriceService::class);
        $lastReceiptDates = $prices->lastReceiptDates();

        return \App\Models\Product::where('is_active', true)
            ->with(['buyUnit', 'productUnits.unit', 'stocks', 'suppliers'])
            ->orderBy('name')
            ->get()
            ->mapWithKeys(fn ($product) => [$product->id => [
                'id' => $product->id,
                'name' => $product->name,
                'barcode' => $product->barcode,
                'stock' => $product->displayStock((float) $product->stocks->sum('quantity')),
                'min_stock' => $product->displayStock((float) $product->min_stock_total),
                'is_low' => (float) $product->stocks->sum('quantity') <= (float) $product->min_stock_total,
            ] + $prices->supplierComparison($product, $lastReceiptDates)])
            ->all();
    }

    // Memastikan semua barang pesanan terdaftar pada supplier yang dipilih.
    private function itemsBelongToSupplier(int $supplierId, array $items): bool
    {
        $productIds = collect($items)
            ->pluck('product_id')
            ->filter()
            ->unique()
            ->values();

        if ($productIds->isEmpty()) {
            return false;
        }

        $matchedCount = DB::table('product_supplier')
            ->where('supplier_id', $supplierId)
            ->whereIn('product_id', $productIds)
            ->count();

        return $matchedCount === $productIds->count();
    }

    // Memastikan satuan yang dipilih memang milik barang pada baris tersebut.
    private function unitsBelongToProducts(array $items): bool
    {
        $pairs = collect($items)
            ->map(fn ($item) => [
                'product_id' => (int) $item['product_id'],
                'product_unit_id' => (int) $item['product_unit_id'],
            ]);

        foreach ($pairs as $pair) {
            $exists = DB::table('product_units')
                ->where('id', $pair['product_unit_id'])
                ->where('product_id', $pair['product_id'])
                ->exists();

            if (! $exists) {
                return false;
            }
        }

        return true;
    }

    // Merapikan seluruh harga dari form sebelum diperiksa oleh validasi.
    private function normalizeItemPrices(Request $request): void
    {
        $items = $request->input('items', []);

        foreach ($items as $index => $item) {
            if (array_key_exists('buy_price', $item)) {
                $items[$index]['buy_price'] = $this->normalizeCurrency($item['buy_price']);
            }
        }

        $request->merge(['items' => $items]);
    }

    // Mengubah teks harga dengan pemisah ribuan dan desimal menjadi angka yang dapat disimpan.
    // contohnya: "Rp 1.234,56" menjadi "1234.56" 
    private function normalizeCurrency(mixed $value): string
    {
        $value = preg_replace('/[^\d,\.]/', '', (string) $value);

        if (str_contains($value, ',') && str_contains($value, '.')) {
            return strrpos($value, ',') > strrpos($value, '.')
                ? str_replace(',', '.', str_replace('.', '', $value))
                : str_replace(',', '', $value);
        }

        if (preg_match('/^\d+\.\d{1,2}$/', $value)) {
            return $value;
        }

        if (preg_match('/^\d+,\d{1,2}$/', $value)) {
            return str_replace(',', '.', $value);
        }

        return str_replace(['.', ','], '', $value);
    }
}
