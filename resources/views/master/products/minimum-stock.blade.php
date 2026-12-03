{{-- Tabel untuk mengisi stok minimum banyak barang di semua gudang dalam satu halaman. --}}
@extends('layouts.app')
@section('title', 'Kelola Stok Minimum')
@section('page-title', 'Kelola Stok Minimum')

@push('styles')
<style>
.minimum-stock-table th,.minimum-stock-table td{vertical-align:middle;white-space:nowrap}
.minimum-stock-table .minimum-stock-name{min-width:200px;white-space:normal}
.minimum-stock-table .minimum-stock-input{width:96px;text-align:right}
.minimum-stock-table .minimum-stock-unit{width:120px}
.minimum-stock-table .minimum-stock-input.is-inactive{background:#f4f6f5;border-style:dashed}
.minimum-stock-table .minimum-stock-input.is-inactive:focus{background:#fff}
.minimum-stock-table tr.is-dirty td{background:#fffaf0}
.minimum-stock-table thead th{position:sticky;top:0;background:#f8f9fa;z-index:3}
@media(min-width:769px){.minimum-stock-table .minimum-stock-name{position:sticky;left:0;background:#fff;z-index:2}.minimum-stock-table thead .minimum-stock-name{z-index:4;background:#f8f9fa}.minimum-stock-table tr.is-dirty .minimum-stock-name{background:#fffaf0}}
</style>
@endpush

@section('content')
@include('master._header', ['icon'=>'sliders', 'title'=>'Kelola Stok Minimum', 'description'=>'Isi batas stok minimum banyak barang untuk semua gudang dalam satu tabel.'])

<form class="app-unified-filter app-filter-bar mb-3" method="GET" id="minimumStockFilter">
    <div class="app-unified-field app-unified-search">
        <label for="minimumStockSearch">Cari Barang</label>
        <input id="minimumStockSearch" type="search" name="search" class="form-control form-control-sm"
               placeholder="Nama / barcode..." value="{{ request('search') }}">
    </div>
    <div class="app-unified-field">
        <label for="minimumStockCategory">Kategori</label>
        <select id="minimumStockCategory" name="category_id" class="form-select form-select-sm">
            <option value="">Semua Kategori</option>
            @foreach($categories as $cat)
            <option value="{{ $cat->id }}" @selected(request('category_id') == $cat->id)>{{ $cat->name }}</option>
            @endforeach
        </select>
    </div>
    <div class="app-unified-field">
        <label for="minimumStockStatus">Status</label>
        <select id="minimumStockStatus" name="status" class="form-select form-select-sm">
            <option value="">Semua Status</option>
            <option value="active" @selected(request('status') === 'active')>Aktif</option>
            <option value="inactive" @selected(request('status') === 'inactive')>Nonaktif</option>
        </select>
    </div>
    <div class="app-unified-actions">
        <button class="btn btn-sm btn-primary"><i class="bi bi-funnel me-1"></i>Terapkan</button>
        <a href="{{ route('master.products.minimum-stock') }}" class="btn btn-sm btn-outline-secondary" title="Reset filter" aria-label="Reset filter"><i class="bi bi-arrow-counterclockwise me-1" aria-hidden="true"></i>Reset</a>
    </div>
</form>

<form method="POST" action="{{ route('master.products.minimum-stock.update') }}" id="minimumStockForm">
    @csrf
    @method('PUT')

    <div class="d-flex flex-wrap gap-2 justify-content-between align-items-center mb-2">
        <div class="small text-muted">
            <i class="bi bi-info-circle me-1"></i>Enter: turun ke barang berikutnya · Tab: pindah ke gudang sebelah.
            Kolom gudang yang kosong (bergaris putus-putus) berarti barang tidak aktif di gudang itu: isi angka (termasuk 0) untuk mengaktifkan, kosongkan untuk menonaktifkan.
            Perubahan tetap diingat saat pindah halaman atau mencari barang, dan baru disimpan saat tombol Simpan Perubahan ditekan.
        </div>
        <div class="d-flex gap-2">
            <x-back-link :fallback="route('master.products.index')" label="Kembali" :small="true" />
            <button type="submit" class="btn btn-primary btn-sm minimum-stock-submit">
                <i class="bi bi-save me-1"></i>Simpan Perubahan (<span class="minimum-stock-count">0</span>)
            </button>
        </div>
    </div>

    <div class="card table-card">
        <div class="card-body p-0">
            <div class="table-responsive" style="max-height:70vh">
                <table class="table table-sm mb-0 minimum-stock-table">
                    <thead>
                        <tr>
                            <th class="minimum-stock-name">Nama Barang</th>
                            <th>Satuan</th>
                            <th class="text-end">Min. Total</th>
                            @foreach($locations as $location)
                            <th class="text-end">{{ $location->name }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($products as $product)
                        @php
                            // Pakai isian lama jika simpan sebelumnya gagal validasi.
                            $row = $rows[$product->id];
                            $oldItem = old("items.{$product->id}");
                            $rowIndex = $loop->index;
                        @endphp
                        <tr data-product-row data-product-id="{{ $product->id }}">
                            <td class="minimum-stock-name">
                                <div class="fw-semibold">{{ $product->name }}</div>
                                <div class="small text-muted">
                                    {{ $product->category->name ?? '-' }}
                                    @unless($product->is_active)<span class="badge bg-secondary ms-1">Nonaktif</span>@endunless
                                </div>
                            </td>
                            <td>
                                <select name="items[{{ $product->id }}][product_unit_id]" class="form-select form-select-sm minimum-stock-unit"
                                        data-original="{{ $row['product_unit_id'] }}"
                                        aria-label="Satuan stok minimum {{ $product->name }}">
                                    @foreach($row['units'] as $productUnit)
                                    <option value="{{ $productUnit->id }}"
                                        @selected((string) ($oldItem['product_unit_id'] ?? $row['product_unit_id']) === (string) $productUnit->id)>
                                        {{ $productUnit->unit->name ?? 'Satuan' }}
                                    </option>
                                    @endforeach
                                </select>
                            </td>
                            <td class="text-end">
                                <input type="number" name="items[{{ $product->id }}][min_stock_total]"
                                       class="form-control form-control-sm minimum-stock-input ms-auto @error("items.{$product->id}.min_stock_total") is-invalid @enderror"
                                       value="{{ $oldItem['min_stock_total'] ?? $row['min_stock_total'] }}" min="0" step="any" placeholder="0"
                                       data-original="{{ $row['min_stock_total'] }}"
                                       data-row="{{ $rowIndex }}" data-col="0" aria-label="Min. total {{ $product->name }}">
                            </td>
                            @foreach($locations as $location)
                            @php($cell = $row['locations'][$location->id])
                            <td class="text-end">
                                <input type="number" name="items[{{ $product->id }}][locations][{{ $location->id }}]"
                                       class="form-control form-control-sm minimum-stock-input ms-auto {{ $cell['active'] ? '' : 'is-inactive' }} @error("items.{$product->id}.locations.{$location->id}") is-invalid @enderror"
                                       value="{{ $oldItem['locations'][$location->id] ?? $cell['value'] }}" min="0" step="any"
                                       data-original="{{ $cell['value'] }}"
                                       placeholder="—"
                                       title="Isi angka (termasuk 0) agar aktif di {{ $location->name }}; kosongkan agar tidak aktif."
                                       data-row="{{ $rowIndex }}" data-col="{{ $loop->iteration }}"
                                       aria-label="Stok minimum {{ $product->name }} di {{ $location->name }}">
                            </td>
                            @endforeach
                        </tr>
                        @empty
                        <tr><td colspan="{{ 3 + $locations->count() }}" class="text-center text-muted py-4">Belum ada barang</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
        @if($products->hasPages())
        <div class="card-footer bg-white">{{ $products->links() }}</div>
        @endif
    </div>
</form>
@endsection

@push('scripts')
<script>
(() => {
    const form = document.getElementById('minimumStockForm');
    if (!form) return;
    const rows = [...form.querySelectorAll('[data-product-row]')];
    const storageKey = 'minimum-stock-changes-{{ auth()->id() }}';
    let leaving = false;

    // Ingat perubahan sementara di tab browser agar tidak hilang saat pindah halaman atau mencari barang.
    // Database baru diubah ketika tombol Simpan Perubahan ditekan.
    const readChanges = () => {
        try { return JSON.parse(sessionStorage.getItem(storageKey) || '{}') || {}; } catch (error) { return {}; }
    };
    let changes = readChanges();
    const writeChanges = () => {
        try {
            Object.keys(changes).length
                ? sessionStorage.setItem(storageKey, JSON.stringify(changes))
                : sessionStorage.removeItem(storageKey);
        } catch (error) {}
    };
    const changeCount = () => Object.keys(changes).length;

    @if(session('minimum_stock_saved'))
    // Perubahan sudah tersimpan, jadi ingatan sementara dikosongkan.
    changes = {};
    writeChanges();
    @endif

    // Bandingkan isian dengan nilai awal; angka yang sama (misalnya 5 dan 5.0) tidak dianggap berubah.
    const isChanged = field => {
        const current = field.value.trim();
        const original = (field.dataset.original ?? '').trim();
        if (current === '' || original === '') return current !== original;
        return field.tagName === 'SELECT' ? current !== original : Number(current) !== Number(original);
    };
    const fieldsOf = row => [...row.querySelectorAll('[data-original]')];

    // Perbarui warna baris dan catatan perubahannya; kotak gudang kosong ditandai tidak aktif.
    const refreshRow = row => {
        const fields = fieldsOf(row);
        row.querySelectorAll('input[name*="[locations]"]').forEach(input => input.classList.toggle('is-inactive', input.value.trim() === ''));
        const dirty = fields.some(isChanged);
        row.classList.toggle('is-dirty', dirty);
        if (dirty) changes[row.dataset.productId] = Object.fromEntries(fields.map(field => [field.name, field.value]));
        else delete changes[row.dataset.productId];
    };
    const refreshCount = () => form.querySelectorAll('.minimum-stock-count').forEach(el => el.textContent = changeCount());

    ['input', 'change'].forEach(type => form.addEventListener(type, event => {
        const row = event.target.closest('[data-product-row]');
        if (!row) return;
        refreshRow(row);
        writeChanges();
        refreshCount();
    }));

    // Enter memindahkan kursor ke barang berikutnya pada kolom yang sama.
    form.addEventListener('keydown', event => {
        const input = event.target;
        if (event.key !== 'Enter' || !input.matches('.minimum-stock-input')) return;
        event.preventDefault();
        const step = event.shiftKey ? -1 : 1;
        const next = form.querySelector(`.minimum-stock-input[data-row="${Number(input.dataset.row) + step}"][data-col="${input.dataset.col}"]`);
        if (next) { next.focus(); next.select(); }
    });

    // Pindah halaman, mencari, atau reset filter tetap di halaman ini, jadi perubahan dibawa tanpa dialog.
    const isThisPage = url => {
        try { return new URL(url, window.location.href).pathname === window.location.pathname; } catch (error) { return false; }
    };
    document.getElementById('minimumStockFilter')?.addEventListener('submit', () => { leaving = true; });

    // Keluar ke menu lain atau tombol Kembali tetap ditanyakan karena perubahan akan dibuang.
    document.addEventListener('click', async event => {
        const link = event.target.closest('a[href]');
        if (!link || leaving) return;
        const href = link.getAttribute('href');
        if (!href || href.startsWith('#') || href.startsWith('javascript:') || link.target === '_blank' || link.dataset.bsToggle
            || event.ctrlKey || event.metaKey || event.shiftKey || event.button !== 0) return;
        if (isThisPage(link.href)) { leaving = true; return; }
        if (!changeCount()) return;
        event.preventDefault();
        event.stopImmediatePropagation();
        const accepted = await appDialog.confirm({
            title: 'Perubahan Belum Disimpan',
            text: `Ada ${changeCount()} barang yang stok minimumnya belum disimpan. Jika dilanjutkan, perubahan tersebut akan hilang.`,
            tone: 'danger',
            confirmText: 'Buang Perubahan',
        });
        if (!accepted) return;
        changes = {};
        writeChanges();
        leaving = true;
        window.location.href = link.href;
    }, true);

    // Kirim semua perubahan dari semua halaman sekaligus.
    form.addEventListener('submit', event => {
        if (!changeCount()) {
            event.preventDefault();
            appDialog.notice({ title: 'Belum Ada Perubahan', text: 'Belum ada stok minimum yang diubah.' });
            return;
        }
        rows.forEach(row => fieldsOf(row).forEach(field => field.disabled = true));
        Object.values(changes).forEach(item => Object.entries(item).forEach(([name, value]) => {
            const hidden = document.createElement('input');
            hidden.type = 'hidden';
            hidden.name = name;
            hidden.value = value;
            form.append(hidden);
        }));
        leaving = true;
    });

    // Dialog bawaan browser hanya tersisa saat tab ditutup atau halaman di-refresh.
    window.addEventListener('beforeunload', event => {
        if (leaving || !changeCount()) return;
        event.preventDefault();
        event.returnValue = '';
    });

    // Isi kembali angka yang sudah diubah sebelumnya untuk barang yang tampil di halaman ini.
    rows.forEach(row => {
        const saved = changes[row.dataset.productId];
        if (saved) fieldsOf(row).forEach(field => { if (field.name in saved) field.value = saved[field.name]; });
        refreshRow(row);
    });
    writeChanges();
    refreshCount();
})();
</script>
@endpush
