{{-- Tampilkan daftar barang sesuai pencarian dan filter. --}}
@extends('layouts.app')
@section('title', 'Barang')
@section('page-title', 'Master Barang')
@section('content')
@include('master._header', ['icon'=>'box-seam', 'title'=>'Data Barang', 'description'=>'Kelola identitas, harga, satuan, barcode, dan persediaan barang.'])
@php
    $canImport = auth()->user()->canAccessRoute('master.products.import');
    $canCreate = auth()->user()->canAccessRoute('master.products.create');
    $canManageMinimumStock = auth()->user()->canAccessRoute('master.products.minimum-stock');
@endphp
@if($canImport || $canCreate || $canManageMinimumStock)
<div class="d-flex flex-wrap gap-2 justify-content-end mb-3 product-list-toolbar">
    @if($canManageMinimumStock)
        <a href="{{ route('master.products.minimum-stock', request()->only(['search', 'category_id', 'status'])) }}" class="btn btn-outline-primary btn-sm">
            <i class="bi bi-sliders me-1"></i> Kelola Stok Minimum
        </a>
    @endif
    @if($canImport)
        <a href="{{ route('master.products.import') }}" class="btn btn-outline-success btn-sm">
            <i class="bi bi-file-earmark-excel me-1"></i> Import Excel
        </a>
    @endif
    @if($canCreate)
        <a href="{{ route('master.products.create') }}" class="btn btn-primary btn-sm">
            <i class="bi bi-plus-circle me-1"></i> Tambah Barang
        </a>
    @endif
</div>
@endif

{{-- Peringatan setelah menyimpan barang yang harga jualnya sama dengan harga beli terakhir. --}}
@if(session('price_warning'))
<div class="alert alert-warning alert-dismissible fade show" role="alert">
    <i class="bi bi-exclamation-triangle me-2" aria-hidden="true"></i>{{ session('price_warning') }}
    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Tutup"></button>
</div>
@endif

{{-- Peringatan barang aktif yang harga jualnya sama dengan atau di bawah harga beli terakhir. --}}
@if($underpricedCount > 0)
<div class="alert alert-warning py-2 d-flex flex-wrap justify-content-between align-items-center gap-2">
    <span><i class="bi bi-exclamation-triangle me-1" aria-hidden="true"></i><strong>{{ number_format($underpricedCount, 0, ',', '.') }} barang</strong> memiliki harga jual sama dengan atau di bawah harga beli terakhir.</span>
    @if(request('price_issue') !== 'underpriced')
    <a href="{{ route('master.products.index', ['price_issue' => 'underpriced']) }}" class="alert-link">Tampilkan <i class="bi bi-arrow-right" aria-hidden="true"></i></a>
    @endif
</div>
@endif

<form class="app-unified-filter app-filter-bar mb-3" method="GET">
    <div class="app-unified-field app-unified-search">
        <label for="productSearch">Cari Barang</label>
        <input id="productSearch" type="search" name="search" class="form-control form-control-sm"
               placeholder="Nama / barcode..." value="{{ request('search') }}">
    </div>
    <div class="app-unified-field">
        <label for="productCategory">Kategori</label>
        <select id="productCategory" name="category_id" class="form-select form-select-sm">
            <option value="">Semua Kategori</option>
            @foreach($categories as $cat)
            <option value="{{ $cat->id }}" {{ request('category_id') == $cat->id ? 'selected' : '' }}>
                {{ $cat->name }}
            </option>
            @endforeach
        </select>
    </div>
    <div class="app-unified-field">
        <label for="productStatus">Status</label>
        <select id="productStatus" name="status" class="form-select form-select-sm">
            <option value="">Semua Status</option>
            <option value="active" @selected(request('status') === 'active')>Aktif</option>
            <option value="inactive" @selected(request('status') === 'inactive')>Nonaktif</option>
        </select>
    </div>
    <div class="app-unified-field">
        <label for="productPriceIssue">Peringatan Harga</label>
        <select id="productPriceIssue" name="price_issue" class="form-select form-select-sm">
            <option value="">Semua Barang</option>
            <option value="underpriced" @selected(request('price_issue') === 'underpriced')>Harga jual ≤ harga beli</option>
        </select>
    </div>
    <div class="app-unified-actions">
        <button class="btn btn-sm btn-primary"><i class="bi bi-funnel me-1"></i>Terapkan</button>
        <a href="{{ route('master.products.index') }}" class="btn btn-sm btn-outline-secondary" title="Reset filter" aria-label="Reset filter"><i class="bi bi-arrow-counterclockwise me-1" aria-hidden="true"></i>Reset</a>
    </div>
</form>

<div class="card table-card">
    <div class="card-body p-0 table-responsive">
        <div class="table-responsive">
            <table class="table table-hover mb-0">
                <thead>
                    <tr>
                        <th width="50">#</th>
                        <th>Nama Barang</th>
                        <th>Kategori</th>
                        <th>Status</th>
                        <th>Satuan</th>
                        <th class="text-end">Harga Beli</th>
                        <th class="text-end">Harga Jual</th>
                        <th class="text-end" title="(harga jual − harga beli) ÷ harga beli, pada satuan jual yang sama">Margin</th>
                        <th class="text-end">Total Stok</th>
                        <th width="120" class="text-center">Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($products as $product)
                    @php
                        // Siapkan total stok dan harga untuk satu baris barang.
                        $totalStock = $product->totalStock();
                        $isLow      = $product->isBelowMinStock();

                        $stokDisplay = $product->displayStock($totalStock);
                        // Harga beli dan jual ditampilkan pada satuan jual default yang sama agar bisa dibandingkan.
                        $saleUnit = $product->productUnits->firstWhere('is_default_sale', true);
                        $priceUnitName = $saleUnit?->unit?->name ?? $product->buyUnit->name ?? '';
                        $sellPrice = (float) ($saleUnit->sell_price ?? $product->sell_price_wholesale);
                        $buyPrice = round($product->lastBuyBaseCost() * (float) ($saleUnit->conversion_to_base ?? ($product->conversion_factor ?: 1)), 2);
                        $marginAmount = $sellPrice - $buyPrice;
                        // Peringatan hanya untuk barang aktif, sama seperti jumlah pada info di atas tabel.
                        $isUnderpriced = $product->is_active && $product->isUnderpriced();
                    @endphp
                    <tr>
                        <td class="text-muted">{{ $products->firstItem() + $loop->index }}</td>
                        <td>
                            <div class="fw-semibold">{{ $product->name }}</div>
                            <div class="small text-muted font-monospace"><i class="bi bi-upc-scan me-1"></i>{{ $product->barcode ?? '-' }}</div>
                            @if($isLow)
                            <span class="badge bg-{{ $totalStock <= 0 ? 'danger' : 'warning text-dark' }}">{{ $totalStock <= 0 ? 'Stok Habis' : 'Stok Rendah' }}</span>
                            @endif
                            @if($isUnderpriced)
                            <span class="badge bg-danger" title="Satuan bermasalah: {{ $product->underpricedUnits()->pluck('unit.name')->filter()->implode(', ') }}">Harga Jual ≤ Harga Beli</span>
                            @endif
                        </td>
                        <td class="text-muted small">{{ $product->category->name ?? '-' }}</td>
                        <td>
                            <span class="badge bg-{{ $product->is_active ? 'success' : 'secondary' }}">
                                {{ $product->is_active ? 'Aktif' : 'Nonaktif' }}
                            </span>
                        </td>
                        <td class="text-muted small">{{ $product->productUnits->pluck('unit.name')->filter()->implode(' / ') ?: ($product->buyUnit->name ?? '-') }}</td>
                        <td class="text-end small text-nowrap">
                            @if($buyPrice > 0)
                                Rp {{ number_format($buyPrice, 0, ',', '.') }}<span class="text-muted"> /{{ $priceUnitName }}</span>
                            @else
                                <span class="text-muted">—</span>
                            @endif
                        </td>
                        <td class="text-end small text-nowrap">Rp {{ number_format($sellPrice, 0, ',', '.') }}<span class="text-muted"> /{{ $priceUnitName }}</span></td>
                        <td class="text-end small text-nowrap">
                            @if($buyPrice > 0)
                                <span class="fw-semibold {{ $marginAmount <= 0 ? 'text-danger' : 'text-success' }}">{{ number_format($marginAmount / $buyPrice * 100, 1, ',', '.') }}%</span>
                            @else
                                <span class="text-muted">—</span>
                            @endif
                        </td>
                        <td class="text-end fw-semibold {{ $totalStock <= 0 ? 'text-danger' : ($isLow ? 'text-warning-emphasis' : '') }}">
                            {{ $stokDisplay }}
                        </td>
                        <td class="text-center">
                            <a href="{{ route('master.products.show', $product) }}"
                               class="btn btn-sm btn-outline-info py-0 px-2" title="Detail">
                                <i class="bi bi-eye"></i>
                            </a>
                            @if(auth()->user()->canAccessRoute('master.products.edit')) <a href="{{ route('master.products.edit', $product) }}"
                               class="btn btn-sm btn-outline-warning py-0 px-2">
                                <i class="bi bi-pencil"></i>
                            </a> @endif
                            @if(auth()->user()->canAccessRoute('master.products.destroy')) <form method="POST" action="{{ route('master.products.destroy', $product) }}"
                                  class="d-inline" data-confirm="Hapus barang ini?">
                                @csrf @method('DELETE')
                                <button class="btn btn-sm btn-outline-danger py-0 px-2">
                                    <i class="bi bi-trash"></i>
                                </button>
                            </form> @endif
                        </td>
                    </tr>
                    @empty
                    <tr><td colspan="10" class="text-center text-muted py-4">Belum ada barang</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
    @if($products->hasPages())
    <div class="card-footer bg-white">{{ $products->links() }}</div>
    @endif
</div>
@endsection
