<?php

namespace App\Services;

use App\Models\Product;

class NotificationService
{
    // Daftar kondisi yang bisa dipilih pada filter notifikasi.
    public const FILTERS = ['expired' => 'Sudah kedaluwarsa', 'out_of_stock' => 'Stok habis', 'expiry_today' => 'Kedaluwarsa hari ini', 'expiry_urgent' => 'Segera kedaluwarsa', 'expiring' => 'Mendekati kedaluwarsa', 'low_stock' => 'Stok rendah', 'return_pending' => 'Perlu Retur/Klaim', 'return_approval'=>'Retur/Klaim Menunggu Persetujuan'];

    // Menghitung notifikasi sekali agar hasilnya bisa dipakai ulang dalam satu request.
    public function forRequest(?\Illuminate\Database\Eloquent\Collection $products = null): array
    {
        if (! request()->attributes->has('inventory.notifications')) {
            request()->attributes->set('inventory.notifications', $this->checkAllProducts($products));
        }

        return request()->attributes->get('inventory.notifications');
    }

    // Mengumpulkan notifikasi produk dan mengurutkan kondisi paling mendesak.
    public function checkAllProducts(?\Illuminate\Database\Eloquent\Collection $products = null): array
    {
        $notifications = [];
        // Menggabungkan masalah yang belum diajukan dan pengajuan yang menunggu persetujuan.
        $issues = $this->returnIssues();
        foreach ($this->returnApprovals() as $id => $approval) {
            $issues[$id]['product'] = $approval['product'];
            $issues[$id]['conditions'] = [...($issues[$id]['conditions'] ?? []), ...$approval['conditions']];
        }
        // Menandai produk yang sudah diperiksa agar tidak diproses dua kali.
        $seen = [];
        $relations = [
            'productLocations.location', 'stocks.location', 'stockBatches' => fn ($q) => $q->where('quantity_remaining', '>', 0), 'stockBatches.location', 'buyUnit', 'retailUnit', 'productUnits.unit',
            'purchaseOrderItems' => fn ($q) => $q->whereHas('purchaseOrder', fn ($orders) => $orders->whereIn('status', ['pending', 'partial'])),
            'purchaseOrderItems.productUnit', 'purchaseOrderItems.purchaseOrder',
        ];
        $consume = function ($product) use (&$notifications, &$seen, $issues) {
            $seen[$product->id] = true;
            foreach ($this->checkProduct($product, $issues[$product->id]['conditions'] ?? []) as $notification) {
                $notifications[] = $notification;
            }
        };
        if ($products !== null) {
            $products->loadMissing($relations)->each($consume);
        } else {
            Product::active()->with($relations)->each($consume);
        }
        // Produk nonaktif tetap diperiksa jika masih memiliki masalah retur atau klaim.
        $remaining = new \Illuminate\Database\Eloquent\Collection(collect($issues)->reject(fn ($issue, $id) => isset($seen[$id]))->pluck('product')->all());
        $remaining->loadMissing($relations)->each($consume);

        return collect($notifications)->sortBy(fn ($item) => [$item['rank'], $item['expired_date'] ?? '9999', mb_strtolower($item['product_name']), $item['product_id']])->values()->all();
    }

    // Membuat satu notifikasi produk dari kondisi stok, kedaluwarsa, dan retur.
    public function checkProduct(Product $product, array $returnConditions = []): array
    {
        $today = today();
        // Memakai ulang hasil penulisan jumlah jika angkanya sama.
        $formatted = [];
        $display = function (float $quantity) use ($product, &$formatted): string {
            $key = (string) $quantity;
            return $formatted[$key] ??= $product->displayStock($quantity);
        };
        $stock = $this->stockConditions($product, $today->toDateString(), $display);
        $conditions = collect([...$stock['conditions'], ...$this->expiryConditions($product, $today, $display), ...$returnConditions])
            ->sortBy(fn ($item) => [$item['rank'], $item['expired_date'] ?? '9999', $item['location_name']])->values();
        if ($conditions->isEmpty()) {
            return [];
        }
        // Memakai kondisi paling mendesak sebagai ringkasan utama produk.
        $primary = $conditions->first();
        $locations = $conditions->flatMap(fn ($item) => $item['location_names'])->unique()->values()->all();
        $badges = $conditions->map(fn ($item) => ['label' => $item['badge_label'], 'class' => $item['badge_class']])->unique('label')->values()->all();
        $incoming = 0.0;
        $orders = [];
        if ($stock['conditions'] !== []) {
            foreach ($product->purchaseOrderItems as $item) {
                if (! in_array($item->purchaseOrder?->status, ['pending', 'partial'], true)) {
                    continue;
                }
                // Menghitung sisa yang bisa diterima dalam satuan dasar, tanpa menghitung ulang jatah PO pengganti.
                $quantity = $item->receivableQuantity() * (float) ($item->productUnit?->conversion_to_base ?? ($product->can_retail ? $product->conversion_factor : 1));
                if ($quantity <= 0) {
                    continue;
                }
                $incoming += $quantity;
                $orders[] = ['id' => $item->purchase_order_id, 'number' => $item->purchaseOrder->po_number, 'quantity' => $display($quantity)];
            }
        }
        // Mengurangi kekurangan stok dengan jumlah yang masih ditunggu dari PO.
        $shortfall = max(0, round($stock['shortfall'] - $incoming, 4));
        $advice = '';
        if ($stock['conditions'] !== []) {
            if ($incoming > 0) {
                $advice = 'Sudah dipesan: '.$display($incoming).', menunggu penerimaan. ';
                $advice .= $shortfall > 0
                    ? 'Masih kurang '.$display($shortfall).' untuk mencapai batas minimum setelah rencana transfer dan PO diterima.'
                    : 'Periksa penerimaan dan distribusi barang sebelum membuat pesanan tambahan.';
            } elseif ($shortfall > 0) {
                $advice = 'Direkomendasikan pengadaan dari supplier untuk memenuhi kekurangan stok sebesar '.$display($shortfall).'.';
            } elseif ($stock['empty']) {
                $advice = 'Total stok layak jual habis. Pertimbangkan pengadaan dari supplier.';
            } elseif ($stock['transfers'] === []) {
                $advice = 'Stok berada pada batas minimum. Pantau kebutuhan sebelum menambah pesanan.';
            }
        }

        return [array_merge($primary, [
            'product_id' => $product->id, 'product_name' => $product->name, 'barcode' => $product->barcode,
            'type' => $conditions->pluck('type')->unique()->count() > 1 ? 'combined' : $primary['type'],
            'level' => $conditions->contains(fn ($item) => $item['level'] === 'danger') ? 'danger' : 'warning',
            'location_name' => count($locations) > 1 ? count($locations).' lokasi' : ($locations[0] ?? $primary['location_name']),
            'location_names' => $locations, 'badges' => $badges, 'conditions' => $conditions->all(),
            'summary' => $primary['message'], 'message' => $conditions->pluck('message')->implode(' '),
            'transfers' => $stock['transfers'], 'incoming_quantity' => $incoming, 'orders' => $orders, 'advice' => $advice, 'shortfall' => $shortfall,
            'suggest_purchase' => $shortfall > 0 || ($stock['empty'] && $incoming <= 0),
        ])];
    }

    // Mengambil pengajuan retur yang menunggu persetujuan untuk pengguna yang boleh menyetujui.
    private function returnApprovals(): array
    {
        if (! auth()->user()?->canAccessRoute('purchase.returns.approve')) return [];
        $returns = \App\Models\PurchaseReturn::where('status', 'draft')->whereHas('items')
            ->with(['createdBy', 'purchaseReceipt.purchaseOrder.supplier',
                'items.purchaseInspection.purchaseOrderItem.product', 'items.purchaseInspection.purchaseOrderItem.productUnit.unit',
                'items.purchaseInspection.quarantineLocation'])->orderBy('id')->get();
        $issues = [];
        foreach ($returns as $return) {
            $order = $return->purchaseReceipt->purchaseOrder;
            foreach ($return->items as $item) {
                $inspection = $item->purchaseInspection;
                $line = $inspection?->purchaseOrderItem;
                $product = $line?->product;
                if (! $product) continue;
                // Barang yang belum dikirim tidak memiliki lokasi penyimpanan.
                $location = $item->kind === 'missing' ? null : $inspection->quarantineLocation;
                $storage = $item->kind === 'missing' ? 'Barang belum diterima; tidak memiliki lokasi penyimpanan.'
                    : ($location ? 'Lokasi penyimpanan retur: '.$location->name.'.' : 'Lokasi penyimpanan retur belum tercatat.');
                $unit = $line->productUnit?->unit?->name;
                $amount = \App\Support\DisplayNumber::quantity((float) $item->quantity).($unit ? ' '.$unit : ' (satuan penerimaan belum tersedia)');
                $label = \App\Models\PurchaseReturnItem::KINDS[$item->kind] ?? $item->kind;
                $message = 'Pengajuan '.$return->return_number.' · '.$order->po_number.' · '.($order->supplier?->name ?? 'Supplier tidak tersedia')
                    .', diajukan oleh '.($return->createdBy?->name ?? 'Pengguna tidak tersedia').' pada '.$return->created_at->format('d/m/Y')
                    .', menunggu persetujuan. '.$label.' '.$amount.'. '.$storage;
                $issues[$product->id]['product'] = $product;
                $issues[$product->id]['conditions'][] = [
                    'kind'=>'return_approval', 'type'=>'return', 'rank'=>2.4, 'level'=>'warning',
                    'badge_label'=>'Retur/Klaim Menunggu Persetujuan', 'badge_class'=>'warning text-dark',
                    'location_ids'=>$location ? [$location->id] : [], 'location_names'=>$location ? [$location->name] : [],
                    'location_name'=>$location?->name ?? ($item->kind === 'missing' ? 'Belum diterima' : 'Belum tercatat'),
                    'message'=>$message, 'return_id'=>$return->id, 'return_number'=>$return->return_number,
                ];
            }
        }
        return $issues;
    }

    // Mencari sisa barang bermasalah yang belum diajukan retur atau klaim.
    private function returnIssues(): array
    {
        $user = auth()->user();
        if (! $user || ! ($user->canAccessRoute('purchase.returns.create') || $user->canAccessRoute('purchase.returns.show') || $user->canAccessRoute('purchase.receipts.show'))) {
            return [];
        }
        $inspections = \App\Models\PurchaseInspection::withClaimableIssues()
            ->whereHas('purchaseReceipt.purchaseOrder', fn ($q) => $q->where('status', '!=', 'completed'))
            ->with(['purchaseReceipt.purchaseOrder.supplier', 'purchaseOrderItem.product', 'purchaseOrderItem.productUnit.unit',
                'quarantineLocation', 'returnItems.purchaseReturn'])->orderBy('id')->get();
        $issues = [];
        foreach ($inspections as $inspection) {
            $product = $inspection->purchaseOrderItem?->product;
            if (! $product) continue;
            $receipt = $inspection->purchaseReceipt;
            $order = $receipt->purchaseOrder;
            foreach (\App\Models\PurchaseReturnItem::KINDS as $kind => $label) {
                // Pengajuan draf dan disetujui mengurangi sisa klaim; pengajuan ditolak tidak dihitung.
                $claimed = $inspection->returnItems->filter(fn ($item) => $item->kind === $kind
                    && in_array($item->purchaseReturn?->status, ['draft', 'approved'], true))->sum('quantity');
                $quantity = max(0, round((float) $inspection->{'quantity_'.$kind} - (float) $claimed, 4));
                if ($quantity <= 0) continue;
                // Menampilkan jumlah pemeriksaan memakai satuan pada item PO.
                $unit = $inspection->purchaseOrderItem->productUnit?->unit?->name;
                $amount = \App\Support\DisplayNumber::quantity($quantity).($unit ? ' '.$unit : ' (satuan penerimaan belum tersedia)');
                $location = $kind === 'missing' ? null : $inspection->quarantineLocation;
                $storage = $kind === 'missing' ? 'Barang belum diterima; tidak memiliki lokasi penyimpanan.'
                    : ($location ? 'Lokasi penyimpanan retur: '.$location->name.'.' : 'Lokasi penyimpanan retur belum tercatat.');
                $supplier = $order->supplier?->name ?? 'Supplier tidak tersedia';
                $message = $label.' '.$amount.' pada penerimaan #'.$receipt->id.' · '.$order->po_number.' · '.$supplier.'. Belum diajukan retur/klaim. '.$storage;
                $issues[$product->id]['product'] = $product;
                $issues[$product->id]['conditions'][] = [
                    'kind'=>'return_pending', 'type'=>'return', 'rank'=>2.5, 'level'=>'warning',
                    'badge_label'=>'Perlu Retur/Klaim', 'badge_class'=>'warning text-dark',
                    'location_ids'=>$location ? [$location->id] : [], 'location_names'=>$location ? [$location->name] : [],
                    'location_name'=>$location?->name ?? ($kind === 'missing' ? 'Belum diterima' : 'Belum tercatat'),
                    'message'=>$message, 'receipt_id'=>$receipt->id, 'issue_kind'=>$kind, 'quantity'=>$quantity,
                    'storage'=>$storage, 'order_number'=>$order->po_number, 'supplier_name'=>$supplier,
                ];
            }
        }
        return $issues;
    }

    // Mengecek stok habis atau rendah serta menyiapkan saran transfer dan pembelian.
    private function stockConditions(Product $product, string $today, callable $display): array
    {
        // Memeriksa semua lokasi dari pengaturan produk, stok, dan batch.
        $ids = $product->productLocations->pluck('location_id')->merge($product->stocks->pluck('location_id'))
            ->merge($product->stockBatches->pluck('location_id'))->unique()->sort()->values();
        $settings = $product->productLocations->keyBy('location_id');
        $stocks = $product->stocks->keyBy('location_id');
        $batches = $product->stockBatches->groupBy('location_id');
        $available = $this->sellableByLocation($product, $today);
        $locations = [];
        foreach ($ids as $id) {
            $setting = $settings->get($id);
            $location = $setting?->location ?? $stocks->get($id)?->location ?? $batches->get($id)?->first()?->location;
            $locations[$id] = ['name' => $location?->name ?? 'Tanpa lokasi', 'quantity' => ($available[$id] ?? 0.0),
                'minimum' => (float) ($setting?->min_stock ?? 0), 'monitored' => $setting !== null,
                'can_supply' => mb_strtolower(trim($location?->name ?? '')) !== 'toko'];
        }
        $total = array_sum(array_column($locations, 'quantity'));
        $minimum = (float) $product->min_stock_total;
        $conditions = [];
        // Menyimpan perkiraan stok setelah saran transfer, tanpa mengubah stok asli.
        $planned = [];
        $targets = [];
        foreach ($locations as $id => $location) {
            $planned[$id] = $location['quantity'];
            // Toko yang kosong ditargetkan minimal satu satuan dasar atau batas minimumnya.
            $targets[$id] = ! $location['can_supply'] && $location['quantity'] <= 0
                ? max(1, $location['minimum']) : $location['minimum'];
            if (($location['monitored'] || ! $location['can_supply']) && $location['quantity'] <= $location['minimum']) {
                $empty = $location['quantity'] <= 0;
                $message = 'Stok '.$product->name.' di '.$location['name'].($empty ? ' habis.' : ' menipis.')
                    .' Tersedia '.$display($location['quantity']).', minimum '.$display($location['minimum']).'.';
                $conditions[] = $this->condition($empty ? 'out_of_stock' : 'low_stock', $message, [$id], [$location['name']]);
            }
        }
        $transfers = [];
        // Memenuhi kekurangan Toko lebih dahulu; gunakan kelebihan gudang sebelum stok minimumnya.
        foreach ($locations as $id => $location) {
            if (! $location['can_supply']) {
                $this->planTransfersTo($id, $targets[$id], $locations, $planned, $transfers);
                $this->planTransfersTo($id, $targets[$id], $locations, $planned, $transfers, useMinimumStock: true);
            }
        }
        // Memenuhi kekurangan gudang yang masih ada setelah Toko terpenuhi, gunakan kelebihan gudang sebelum stok minimumnya.
        foreach ($locations as $id => $location) {
            if ($location['can_supply'] && $location['monitored']) {
                $this->planTransfersTo($id, $targets[$id], $locations, $planned, $transfers);
            }
        }
        // Menyarankan asal transfer untuk Toko yang tepat di batas minimum jika masih ada kelebihan stok.
        $sourceId = null;
        $largestSurplus = 0.0;
        foreach ($locations as $id => $location) {
            $surplus = round($planned[$id] - $location['minimum'], 4);
            if ($location['can_supply'] && $surplus > $largestSurplus) {
                $sourceId = $id;
                $largestSurplus = $surplus;
            }
        }
        if ($sourceId !== null) {
            foreach ($locations as $id => $location) {
                if (! $location['can_supply'] && $location['quantity'] > 0 && $location['quantity'] === $location['minimum']) {
                    $transfers[] = ['source_id' => $sourceId, 'destination_id' => $id, 'quantity' => null,
                        'message' => 'Direkomendasikan transfer stok dari '.$locations[$sourceId]['name'].' ke '.$location['name'].'.'];
                }
            }
        }
        // Menghitung kekurangan yang masih tersisa setelah rencana transfer.
        $locationShortfall = 0.0;
        foreach ($locations as $id => $location) {
            if ($location['monitored'] || ! $location['can_supply']) {
                $locationShortfall += max(0, $targets[$id] - $planned[$id]);
            }
        }
        // Menyusun peringatan stok habis atau rendah untuk total stok, bukan per lokasi.
        if ($total <= 0 || ($minimum > 0 && $total <= $minimum)) {
            $message = 'Total stok layak jual '.$product->name.($total <= 0 ? ' habis.' : ' rendah.')
                .' Tersedia '.$display($total).', minimum '.$display($minimum).'.';
            $conditions[] = $this->condition($total <= 0 ? 'out_of_stock' : 'low_stock', $message, $ids->all(), array_column($locations, 'name'));
        }

        return ['conditions' => $conditions, 'transfers' => array_values($transfers), 'empty' => $total <= 0,
            'shortfall' => max($locationShortfall, $minimum - $total, 0)];
    }

    // Menyusun saran transfer untuk satu lokasi tanpa memindahkan stok di database.
    private function planTransfersTo(int $destinationId, float $target, array $locations, array &$planned, array &$transfers, bool $useMinimumStock = false): void
    {
        // Menghitung jumlah yang dibutuhkan untuk mencapai target, tanpa mengubah stok asli.
        // target = Stok minimum lokasi, planned = perkiraan stok setelah transfer/ jumlah stok saat ini, transfers = saran transfer yang sudah dibuat.
        $needed = round($target - $planned[$destinationId], 4);
        if ($needed <= 0) {
            return;
        }

        $sources = [];
        foreach ($locations as $id => $location) {
            if ($id !== $destinationId && $location['can_supply']) {
                // Biasanya menyisakan stok minimum; jika diizinkan, seluruh stok sumber boleh dipakai.
                $available = round($planned[$id] - ($useMinimumStock ? 0 : $location['minimum']), 4);
                if ($available > 0) {
                    $sources[$id] = $available;
                }
            }
        }
        // Mendahulukan sumber dengan jumlah tersedia paling banyak.
        arsort($sources, SORT_NUMERIC);

        foreach ($sources as $sourceId => $available) {
            $quantity = min($available, $needed);
            $route = $sourceId.':'.$destinationId;
            $transfers[$route] ??= ['source_id' => $sourceId, 'destination_id' => $destinationId, 'quantity' => 0.0,
                'message' => 'Direkomendasikan transfer stok dari '.$locations[$sourceId]['name'].' ke '.$locations[$destinationId]['name'].'.'];
            $transfers[$route]['quantity'] = round($transfers[$route]['quantity'] + $quantity, 4);
            // Memperbarui perkiraan agar stok yang sama tidak disarankan dua kali.
            $planned[$sourceId] = round($planned[$sourceId] - $quantity, 4);
            $planned[$destinationId] = round($planned[$destinationId] + $quantity, 4);
            $needed = round($needed - $quantity, 4);
            if ($needed <= 0) {
                break;
            }
        }
    }

    // Membuat peringatan untuk batch yang kedaluwarsa atau tersisa hingga 90 hari.
    private function expiryConditions(Product $product, \Carbon\CarbonInterface $today, callable $display): array
    {
        if (! $product->is_expirable) {
            return [];
        }
        $cutoff = $today->copy()->addDays(\App\Support\ExpiryStatus::WARNING_DAYS)->toDateString();
        $conditions = [];
        $dates = [];
        foreach ($product->stockBatches as $batch) {
            $quantity = (float) $batch->quantity_remaining;
            $rawDate = ($batch->getAttributes()['expired_date'] ?? null);
            if ($quantity <= 0 || ! $rawDate || substr($rawDate, 0, 10) > $cutoff) {
                continue;
            }
            $dateKey = substr($rawDate, 0, 10);
            // Memakai ulang status dan teks jika tanggal kedaluwarsanya sama.
            if (! isset($dates[$dateKey])) {
                $expiry = \Carbon\Carbon::parse($dateKey);
                $days = (int) $today->diffInDays($expiry, false);
                $kind = $days < 0 ? 'expired' : ($days === 0 ? 'expiry_today' : ($days <= \App\Support\ExpiryStatus::URGENT_DAYS ? 'expiry_urgent' : 'expiring'));
                $date = $expiry->format('d/m/Y');
                $text = $days < 0 ? "sudah kedaluwarsa sejak {$date}" : ($days === 0 ? 'kedaluwarsa hari ini' : "akan kedaluwarsa pada {$date} (sisa {$days} hari)");
                $dates[$dateKey] = [$kind, $text];
            }
            [$kind, $text] = $dates[$dateKey];
            $location = $batch->location?->name ?? 'Tanpa lokasi';
            $conditions[] = array_merge($this->condition($kind, "Stok {$product->name} di {$location} {$text}. Sisa ".$display($quantity).'.',
                [(int) $batch->location_id], [$location]), ['expired_date' => $dateKey]);
        }
        return $conditions;
    }

    // Menyiapkan pesan, lokasi, urutan prioritas, dan warna untuk satu kondisi.
    private function condition(string $kind, string $message, array $ids, array $names): array
    {
        $rank = match ($kind) {
            'expired' => 0, 'out_of_stock' => 1, 'expiry_today' => 2,
            'expiry_urgent' => 2.2, 'expiring' => 3, default => 4,
        };
        $label = match ($kind) {
            'expired' => 'Kedaluwarsa', 'out_of_stock' => 'Stok Habis', 'expiry_today' => 'Kedaluwarsa Hari Ini',
            'expiry_urgent' => 'Segera Kedaluwarsa', 'expiring' => 'Mendekati Kedaluwarsa', default => 'Stok Rendah',
        };

        return ['kind' => $kind, 'type' => in_array($kind, ['expired', 'expiry_today', 'expiry_urgent', 'expiring'], true) ? 'expiry' : 'stock',
            'rank' => $rank, 'level' => in_array($kind, ['expired', 'expiry_today', 'expiry_urgent', 'out_of_stock'], true) ? 'danger' : 'warning', 'badge_label' => $label, 'badge_class' => $kind === 'expiry_urgent' ? 'expiry-urgent' : (in_array($kind, ['expired', 'expiry_today', 'out_of_stock'], true) ? 'danger' : 'warning text-dark'),
            'location_ids' => $ids, 'location_names' => $names, 'location_name' => count($names) === 1 ? $names[0] : 'Semua lokasi', 'message' => $message];
    }

    // Menghitung produk yang perlu perhatian, bukan jumlah rincian kondisinya.
    public function countNotifications(): int
    {
        return count($this->forRequest());
    }

    // Menghitung stok layak jual per lokasi dalam satuan dasar.
    public function sellableByLocation(Product $product, ?string $today = null): array
    {
        if (! $product->is_expirable) {
            return $product->stocks->pluck('quantity', 'location_id')->map(fn ($quantity) => (float) $quantity)->all();
        }
        // Batch tanpa tanggal atau belum lewat tanggal kedaluwarsa masih dihitung.
        $today ??= today()->toDateString();
        $quantities = [];
        foreach ($product->stockBatches as $batch) {
            $quantity = (float) $batch->quantity_remaining;
            $date = ($batch->getAttributes()['expired_date'] ?? null);
            if ($quantity > 0 && (! $date || substr($date, 0, 10) >= $today)) {
                $id = $batch->location_id;
                $quantities[$id] = ($quantities[$id] ?? 0) + $quantity;
            }
        }
        return $quantities;
    }
}
