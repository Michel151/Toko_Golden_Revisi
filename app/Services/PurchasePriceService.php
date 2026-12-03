<?php

namespace App\Services;

use App\Models\{Product, PurchaseOrderItem, PurchaseReceipt};
use Brick\Math\{BigDecimal, RoundingMode};
use Illuminate\Validation\ValidationException;

class PurchasePriceService
{
    // Menyiapkan pilihan satuan dan harga barang, dengan harga supplier sebagai acuan jika tersedia.
    public function supplierProduct(Product $product): array
    {
        $purchase = $product->productUnits->firstWhere('is_default_purchase', true);
        $conversion = $purchase?->conversion_to_base ?? ($product->can_retail ? $product->conversion_factor : 1);
        $supplierPrice = $product->pivot?->buy_price;
        $price = $supplierPrice ?? $purchase?->buy_price ?? $product->buy_price;
        $hasSupplierPrice = $supplierPrice !== null;
        return [
            'id'=>$product->id, 'name'=>$product->name, 'barcode'=>$product->barcode,
            'unit'=>$purchase?->unit?->name ?? $product->buyUnit?->name,
            'price'=>(float) $price, 'price_source'=>$hasSupplierPrice ? 'supplier' : 'master',
            'units'=>$product->productUnits->sortByDesc('conversion_to_base')->map(fn ($unit) => [
                'id'=>$unit->id, 'name'=>$unit->unit->name,
                'buy_price'=>$hasSupplierPrice ? (float) $this->convert($price, $conversion, $unit->conversion_to_base) : (float) $unit->buy_price,
                'is_default_purchase'=>$unit->is_default_purchase,
                'conversion'=>(float) $unit->conversion_to_base,
            ])->values()->all(),
        ];
    }

    // Memperbarui harga beli master dari penerimaan biasa terbaru sesuai konversi satuan.
    public function updateMaster(PurchaseOrderItem $item, PurchaseReceipt $receipt): void
    {
        $product = Product::whereKey($item->product_id)->lockForUpdate()->firstOrFail();
        $latest = PurchaseReceipt::whereHas('items', fn ($query) => $query->where('product_id', $product->id)->where('quantity_received', '>', 0))
            ->whereHas('purchaseOrder', fn ($query) => $query->whereNull('root_purchase_order_id'))
            ->latest('receipt_date')->latest('id')->value('id');
        if ((int) $latest !== $receipt->id) return;
        $units = $product->productUnits()->orderBy('id')->lockForUpdate()->get();
        $receivedUnit = $units->firstWhere('id', $item->product_unit_id);
        if (!$receivedUnit) throw ValidationException::withMessages(['items'=>'Satuan penerimaan tidak lagi terdaftar pada barang.']);
        $purchase = $units->firstWhere('is_default_purchase', true) ?? $units->firstWhere('unit_id', $product->buy_unit_id);
        if (!$purchase) throw ValidationException::withMessages(['items'=>'Satuan pembelian default barang tidak valid.']);
        $prices = [];
        foreach ($units as $unit) $prices[$unit->id] = $this->convert($item->buy_price, $receivedUnit->conversion_to_base, $unit->conversion_to_base);
        foreach ($units as $unit) $unit->update(['buy_price'=>$prices[$unit->id]]);
        $product->update(['buy_price'=>$prices[$purchase->id]]);
    }

    // Memperbarui harga barang khusus untuk supplier pengirim dari penerimaan biasa terbaru supplier tersebut.
    // Setiap supplier menyimpan harganya sendiri (per satuan beli default), jadi supplier lain tidak ikut berubah.
    public function updateSupplier(PurchaseOrderItem $item, PurchaseReceipt $receipt): void
    {
        $supplierId = $receipt->purchaseOrder?->supplier_id;
        if (!$supplierId) return;
        $product = Product::whereKey($item->product_id)->firstOrFail();
        $link = $product->suppliers()->whereKey($supplierId)->lockForUpdate()->first();
        if (!$link) return;
        $latest = PurchaseReceipt::whereHas('items', fn ($query) => $query->where('product_id', $product->id)->where('quantity_received', '>', 0))
            ->whereHas('purchaseOrder', fn ($query) => $query->whereNull('root_purchase_order_id')->where('supplier_id', $supplierId))
            ->latest('receipt_date')->latest('id')->value('id');
        if ((int) $latest !== $receipt->id) return;
        $units = $product->productUnits()->get();
        $receivedUnit = $units->firstWhere('id', $item->product_unit_id);
        $purchase = $units->firstWhere('is_default_purchase', true) ?? $units->firstWhere('unit_id', $product->buy_unit_id);
        if (!$receivedUnit || !$purchase) return;
        $product->suppliers()->updateExistingPivot($supplierId, [
            'buy_price' => $this->convert($item->buy_price, $receivedUnit->conversion_to_base, $purchase->conversion_to_base),
        ]);
    }

    // Menyusun perbandingan harga semua supplier untuk satu barang, termurah lebih dulu.
    // Harga 0 berarti supplier belum pernah mengirim dan harganya belum diisi, jadi ditaruh paling akhir.
    public function supplierComparison(Product $product, ?array $lastReceiptDates = null): array
    {
        $lastReceiptDates ??= $this->lastReceiptDates($product->id);
        $purchase = $product->productUnits->firstWhere('is_default_purchase', true);
        $rows = $product->suppliers->map(fn ($supplier) => [
            'id' => $supplier->id,
            'name' => $supplier->name,
            'price' => (float) $supplier->pivot->buy_price,
            'last_receipt_date' => $lastReceiptDates[$supplier->id.'|'.$product->id] ?? null,
        ])->sort(fn ($a, $b) => [$a['price'] <= 0, $a['price'], $a['name']] <=> [$b['price'] <= 0, $b['price'], $b['name']])->values();
        $cheapest = $rows->first(fn ($row) => $row['price'] > 0)['price'] ?? null;

        return [
            'unit' => $purchase?->unit?->name ?? $product->buyUnit?->name,
            'conversion' => (float) ($purchase?->conversion_to_base ?? 1),
            'suppliers' => $rows->map(fn ($row) => $row + ['is_cheapest' => $cheapest !== null && $row['price'] == $cheapest])->all(),
        ];
    }

    // Tanggal penerimaan biasa terakhir per pasangan supplier dan barang, dengan kunci "supplier|barang".
    public function lastReceiptDates(?int $productId = null): array
    {
        return \Illuminate\Support\Facades\DB::table('purchase_receipt_items as ri')
            ->join('purchase_receipts as r', 'r.id', '=', 'ri.purchase_receipt_id')
            ->join('purchase_orders as po', 'po.id', '=', 'r.purchase_order_id')
            ->whereNull('po.root_purchase_order_id')
            ->where('ri.quantity_received', '>', 0)
            ->when($productId, fn ($query) => $query->where('ri.product_id', $productId))
            ->groupBy('po.supplier_id', 'ri.product_id')
            ->selectRaw('po.supplier_id, ri.product_id, MAX(r.receipt_date) as last_date')
            ->get()
            ->mapWithKeys(fn ($row) => [$row->supplier_id.'|'.$row->product_id => substr((string) $row->last_date, 0, 10)])
            ->all();
    }

    // Menghitung harga pada satuan tujuan berdasarkan perbandingan konversinya.
    private function convert(string|float|int $price, string|float|int $from, string|float|int $to): string
    {
        if ((float) $from <= 0 || (float) $to <= 0) throw ValidationException::withMessages(['items'=>'Konversi satuan barang harus lebih besar dari nol.']);
        $result = BigDecimal::of((string) $price)->multipliedBy((string) $to)->dividedBy((string) $from, 2, RoundingMode::HalfUp);
        if ($result->isLessThan(0) || $result->isGreaterThan('9999999999999.99')) throw ValidationException::withMessages(['items'=>'Harga hasil konversi melebihi batas penyimpanan.']);
        return (string) $result;
    }
}
