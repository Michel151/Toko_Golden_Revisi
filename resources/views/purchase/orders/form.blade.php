@extends('layouts.app')
@section('title', isset($order) ? 'Ubah PO' : 'Buat Purchase Order')
@section('page-title', isset($order) ? 'Ubah Purchase Order' : 'Buat Purchase Order')
@push('styles')
<style data-po-search-styles>{!! file_get_contents(public_path('vendor/tom-select-2.4.3/tom-select.bootstrap5.min.css')) !!}</style>
<style>
#itemsTable { min-width:800px; }
#itemsTable .input-group { flex-wrap:nowrap; }
.po-search-select { width:100%;min-width:0; }
.po-search-select .ts-control { border-color:var(--app-border);border-radius:6px;min-height:38px; }
#itemsTable .po-search-select .ts-control { min-height:32px;padding:4px 28px 4px 8px; }
.po-search-select .ts-control > .item { min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;max-width:100%; }
.po-search-select.focus .ts-control { border-color:#198754;box-shadow:0 0 0 .2rem rgba(25,135,84,.15); }
.po-search-dropdown { z-index:1040;border:1px solid var(--app-border);border-radius:6px;box-shadow:0 6px 18px rgba(0,0,0,.12); }
.po-search-dropdown .ts-dropdown-content { max-height:260px; }
.po-search-dropdown .option { padding:8px 12px;overflow-wrap:anywhere; }
.po-search-dropdown .active { background:#e6f1eb;color:#153a2b; }
#compareResult .table { min-width:560px; }
#compareResult tr.is-cheapest td { background:#f1f8f4; }
.po-price-hint { margin-top:4px;font-size:.78rem;line-height:1.3; }
.po-price-hint button { padding:0;border:0;background:none;color:#b25e09;text-align:left; }
.po-price-hint button:hover { text-decoration:underline; }
.item-row.is-picked td { background:#fff8e1;transition:background .6s; }
</style>
@endpush

@section('content')
@if($notificationProduct ?? null)
<div class="alert alert-info">Membuat PO untuk <strong>{{ $notificationProduct->name }}</strong>. {{ $suppliers->isEmpty() ? 'Produk belum terhubung ke supplier. Atur supplier produk sebelum membuat PO.' : 'Pilih supplier, lalu periksa satuan, jumlah, dan harga sebelum menyimpan.' }}</div>
@endif
<div class="procurement-heading d-flex justify-content-between align-items-center mb-3"><div class="d-flex align-items-center gap-3"><div class="heading-icon"><i class="bi bi-cart-plus"></i></div><div><h5 class="fw-bold mb-1">{{ isset($order) ? 'Ubah Purchase Order' : 'Purchase Order Baru' }}</h5><div class="small text-white-50">Pilih supplier dan susun daftar barang yang akan dipesan</div></div></div>@isset($order)<span class="badge bg-warning text-dark font-monospace">{{ $order->po_number }}</span>@endisset</div>
{{-- Form yang sama digunakan untuk membuat PO baru atau memperbarui draf. --}}
<form method="POST" action="{{ isset($order) ? route('purchase.orders.update', $order) : route('purchase.orders.store') }}">
    @csrf @isset($order) @method('PUT') @endisset

    <div class="row g-3">
        {{-- Jalur "cari barang dulu": owner tidak perlu ingat barang ini dijual supplier mana dan berapa harganya. --}}
        <div class="col-12">
            <div class="card table-card" id="supplierComparePanel">
                <div class="card-header bg-white border-0 pt-3">
                    <h6 class="fw-bold mb-1"><i class="bi bi-search me-2"></i>Cari Barang untuk Bandingkan Harga Supplier</h6>
                    <small class="text-muted">Lupa barang dijual supplier mana? Cari barangnya, bandingkan harga, lalu klik Pilih untuk memakai supplier tersebut.</small>
                </div>
                <div class="card-body pt-2">
                    <div class="col-md-6 px-0 d-flex gap-2 align-items-start">
                        <div class="flex-grow-1" style="min-width:0">
                        <select id="compareProductSelect" aria-label="Cari barang untuk dibandingkan">
                            <option value="">-- Cari Barang --</option>
                            @foreach($productComparisonsJson as $compareProduct)
                            <option value="{{ $compareProduct['id'] }}">{{ $compareProduct['name'] }}</option>
                            @endforeach
                        </select>
                        </div>
                        <button type="button" class="btn btn-outline-secondary" id="compareClear" title="Kosongkan pencarian" aria-label="Kosongkan pencarian" hidden><i class="bi bi-x-lg"></i></button>
                    </div>
                    <div id="compareResult" class="mt-3" hidden></div>
                </div>
            </div>
        </div>

        <div class="col-12">
            <div class="card table-card">
                <div class="card-header bg-white border-0 pt-3">
                    <h6 class="fw-bold mb-0"><i class="bi bi-info-circle me-2"></i>Informasi PO</h6>
                </div>
                <div class="card-body">
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label for="supplierSelect" class="form-label fw-semibold">Supplier <span class="text-danger">*</span></label>
                            <select name="supplier_id" id="supplierSelect" class="form-select @error('supplier_id') is-invalid @enderror" required>
                                <option value="">-- Pilih Supplier --</option>
                                @foreach($suppliers as $s)
                                <option value="{{ $s->id }}" {{ old('supplier_id', $order->supplier_id ?? $selectedSupplierId ?? '') == $s->id ? 'selected' : '' }}>{{ $s->name }}</option>
                                @endforeach
                            </select>
                            @error('supplier_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-semibold">Tanggal Order <span class="text-danger">*</span></label>
                            <input type="date" name="order_date" class="form-control"
                                   value="{{ old('order_date', isset($order) ? $order->order_date->format('Y-m-d') : date('Y-m-d')) }}" required>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="col-12">
            <div class="card table-card">
                <div class="card-header bg-white border-0 pt-3 d-flex justify-content-between align-items-center">
                    <h6 class="fw-bold mb-0"><i class="bi bi-list-ul me-2"></i>Daftar Barang</h6>
                </div>
                @error('items')<div class="alert alert-danger mx-3 mb-0">{{ $message }}</div>@enderror
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table mb-0" id="itemsTable">
                            <thead>
                                <tr>
                                    <th style="width:35%">Barang</th>
                                    <th style="width:20%">Satuan Beli</th>
                                    <th style="width:15%">Jumlah</th>
                                    <th style="width:20%">Harga Beli (Rp)</th>
                                    <th style="width:10%"></th>
                                </tr>
                            </thead>
                            <tbody id="itemsBody">
                                @php
                                    // Memakai input sebelumnya, rincian PO saat edit, atau satu baris awal untuk form baru.
                                    $formItems = old('items', isset($order) ? $order->items->map(fn ($item) => $item->only(['product_id', 'product_unit_id', 'quantity_ordered', 'buy_price']))->all() : []);
                                    $formItems = is_array($formItems) ? array_values(array_filter($formItems, 'is_array')) : [];
                                    if (!$formItems && ($notificationProduct ?? null) && $products->contains('id', $notificationProduct->id)) $formItems = [['product_id'=>$notificationProduct->id, 'product_unit_id'=>'', 'quantity_ordered'=>1, 'buy_price'=>0]];
                                    if (!$formItems) $formItems = [['product_id'=>'', 'product_unit_id'=>'', 'quantity_ordered'=>1, 'buy_price'=>0]];
                                @endphp
                                    @foreach($formItems as $i => $item)
                                    @php $rowProduct = $products->firstWhere('id', $item['product_id'] ?? null); @endphp
                                    <tr class="item-row">
                                        <td>
                                            <select name="items[{{ $i }}][product_id]" class="form-select form-select-sm product-select" required>
                                                <option value="">-- Pilih Barang --</option>
                                                @foreach($products as $p)
                                                <option value="{{ $p->id }}" @selected(($item['product_id'] ?? '') == $p->id)>{{ $p->name }}</option>
                                                @endforeach
                                            </select>
                                        </td>
                                        <td>
                                            <select name="items[{{ $i }}][product_unit_id]" class="form-select form-select-sm product-unit-select" required>
                                                <option value="">Pilih satuan</option>
                                                @foreach($rowProduct?->productUnits->sortByDesc('conversion_to_base') ?? [] as $productUnit)
                                                <option value="{{ $productUnit->id }}" data-price="{{ $productUnit->buy_price }}" @selected(($item['product_unit_id'] ?? '') == $productUnit->id)>{{ $productUnit->unit->name }}</option>
                                                @endforeach
                                            </select>
                                        </td>
                                        <td><input type="number" name="items[{{ $i }}][quantity_ordered]" class="form-control form-control-sm" value="{{ $item['quantity_ordered'] ?? 1 }}" min="1" step="1" required></td>
                                        <td><div class="input-group input-group-sm"><span class="input-group-text">Rp</span><input type="text" name="items[{{ $i }}][buy_price]" class="form-control js-decimal-currency" value="{{ $item['buy_price'] ?? 0 }}" inputmode="decimal" required></div><div class="po-price-hint" hidden></div></td>
                                        <td><button type="button" class="btn btn-sm btn-outline-danger py-0 remove-item"><i class="bi bi-trash"></i></button></td>
                                    </tr>
                                    @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
                <div class="card-footer bg-white border-top p-3">
                    <button type="button" class="btn btn-sm btn-outline-primary" id="addItemBottom" {{ old('supplier_id', $order->supplier_id ?? $selectedSupplierId ?? '') ? '' : 'disabled' }}>
                        <i class="bi bi-plus-circle me-1"></i> Tambah Barang
                    </button>
                </div>
            </div>
        </div>

        <div class="col-12 d-flex flex-wrap gap-2">
            {{-- Nilai intent menentukan apakah PO disimpan sebagai draf atau langsung dikonfirmasi. --}}
            <button type="submit" name="intent" value="draft" class="btn btn-outline-primary">
                <i class="bi bi-save me-1"></i>Simpan Draf
            </button>
            @if(auth()->user()->canAccessRoute('purchase.orders.confirm'))
            <button type="submit" name="intent" value="confirm" class="btn btn-primary"><i class="bi bi-check-circle me-1"></i>Konfirmasi PO</button>
            @endif
            <x-back-link :fallback="route('purchase.orders.index')" label="Batal" :small="false" />
        </div>
    </div>
</form>

@push('scripts')
<script data-po-search-library>{!! file_get_contents(public_path('vendor/tom-select-2.4.3/tom-select.complete.min.js')) !!}</script>
<script data-po-search-controls>{!! file_get_contents(public_path('js/purchase-search.js')) !!}</script>
<script>
const productsBySupplier = {!! json_encode($supplierProductsJson) !!};
const productComparisons = {{ Js::from((object) $productComparisonsJson) }};
const supplierSelect = document.getElementById('supplierSelect');
const addItemBottomButton = document.getElementById('addItemBottom');
let rowIndex = {{ count($formItems) }};
let activeSupplierId = supplierSelect.value;
let changingSupplier = false;

// Mengambil pilihan barang milik supplier yang sedang dipilih.
function currentProducts() {
    return productsBySupplier[supplierSelect.value] || [];
}

// Mengubah karakter khusus agar nama barang aman dimasukkan ke HTML.
function escapeHtml(value) {
    return String(value).replace(/[&<>"']/g, (char) => ({
        '&': '&amp;',
        '<': '&lt;',
        '>': '&gt;',
        '"': '&quot;',
        "'": '&#039;',
    }[char]));
}

// Membuat pilihan barang untuk dropdown dari daftar supplier aktif.
function buildProductOptions(selectedId = '') {
    return currentProducts().map(p =>
        `<option value="${p.id}" ${p.id == selectedId ? 'selected' : ''}>${escapeHtml(p.name)}</option>`
    ).join('');
}

// Membuat pilihan satuan dan memilih satuan beli default jika belum ada pilihan.
function buildUnitOptions(product, selectedId = '') {
    if (!product || !product.units || !product.units.length) {
        return '<option value="">Pilih satuan</option>';
    }

    return product.units.map(unit => {
        const selected = String(unit.id) === String(selectedId) || (!selectedId && unit.is_default_purchase) ? 'selected' : '';
        return `<option value="${unit.id}" data-price="${unit.buy_price}" ${selected}>${escapeHtml(unit.name)}</option>`;
    }).join('');
}

// Mencari data barang yang dipilih pada satu baris form.
function selectedProduct(row) {
    const productId = row.querySelector('select.product-select').value;
    return currentProducts().find(product => String(product.id) === String(productId));
}

// Menyesuaikan pilihan satuan dan harga ketika barang berubah.
function updateUnitOptions(row, selectedUnitId = '') {
    const product = selectedProduct(row);
    const unitSelect = row.querySelector('.product-unit-select');
    unitSelect.innerHTML = buildUnitOptions(product, selectedUnitId);
    const selectedUnit = unitSelect.options[unitSelect.selectedIndex];
    row.querySelector('[name$="[buy_price]"]').value = formatDecimalCurrencyValue(selectedUnit?.dataset.price ?? product?.price ?? 0);
    showPriceSource(row, product?.price_source === 'master' ? 'Acuan Master Barang' : 'Harga supplier');
    updateCheaperHint(row);
}

// Menampilkan Rupiah dengan format Indonesia, misalnya Rp 63.000.
function formatRupiah(value) {
    return 'Rp ' + (formatDecimalCurrencyValue(Number(value || 0).toFixed(2)) || '0');
}

// Memberi tahu jika barang pada baris ini lebih murah di supplier lain (dibandingkan per satuan dasar).
function updateCheaperHint(row) {
    const hint = row.querySelector('.po-price-hint');
    if (!hint) return;
    const productId = row.querySelector('select.product-select').value;
    const comparison = productComparisons[productId];
    const unitSelect = row.querySelector('.product-unit-select');
    const unit = selectedProduct(row)?.units?.find(item => String(item.id) === String(unitSelect.value));
    const price = Number(normalizeDecimalCurrencyValue(row.querySelector('[name$="[buy_price]"]').value) || 0);
    hint.hidden = true;
    hint.innerHTML = '';
    if (!comparison || !unit || !(unit.conversion > 0) || !(comparison.conversion > 0) || price <= 0) return;
    const rowBaseCost = price / unit.conversion;
    const cheaper = comparison.suppliers
        .filter(supplier => String(supplier.id) !== String(supplierSelect.value) && supplier.price > 0)
        .map(supplier => ({ ...supplier, baseCost: supplier.price / comparison.conversion }))
        .filter(supplier => supplier.baseCost < rowBaseCost - 0.005)
        .sort((a, b) => a.baseCost - b.baseCost)[0];
    if (!cheaper) return;
    hint.innerHTML = `<button type="button" title="Lihat perbandingan harga semua supplier"><i class="bi bi-info-circle me-1"></i>${escapeHtml(cheaper.name)}: ${formatRupiah(cheaper.baseCost * unit.conversion)} /${escapeHtml(unit.name)} (lebih murah)</button>`;
    hint.querySelector('button').addEventListener('click', () => showComparison(productId, true));
    hint.hidden = false;
}

// Memberi keterangan asal harga pada kolom harga beli.
function showPriceSource(row, text) {
    const input = row.querySelector('[name$="[buy_price]"]');
    input.title = text;
    input.setAttribute('aria-description', text);
}

// Membuat satu baris input barang dengan nomor items yang baru.
function createItemRow(index) {
    const row = document.createElement('tr');
    row.className = 'item-row';
    row.innerHTML = `
        <td>
            <select name="items[${index}][product_id]" class="form-select form-select-sm product-select" required>
                <option value="">-- Pilih Barang --</option>
                ${buildProductOptions()}
            </select>
        </td>
        <td><select name="items[${index}][product_unit_id]" class="form-select form-select-sm product-unit-select" required><option value="">Pilih satuan</option></select></td>
        <td><input type="number" name="items[${index}][quantity_ordered]" class="form-control form-control-sm" min="1" step="1" value="1" required></td>
        <td><div class="input-group input-group-sm"><span class="input-group-text">Rp</span><input type="text" name="items[${index}][buy_price]" class="form-control js-decimal-currency" inputmode="decimal" value="0" required></div><div class="po-price-hint" hidden></div></td>
        <td><button type="button" class="btn btn-sm btn-outline-danger py-0 remove-item"><i class="bi bi-trash"></i></button></td>
    `;
    const notificationProductId = {{ Js::from($notificationProduct->id ?? null) }};
    if (index === 0 && notificationProductId && currentProducts().some(p => String(p.id) === String(notificationProductId))) {
        row.querySelector('.product-select').value = notificationProductId;
        updateUnitOptions(row);
    }
    bindEvents(row);
    initializeDecimalCurrencyInputs(row);
    return row;
}

// Menambahkan baris barang setelah supplier dipilih.
function addItemRow() {
    if (! supplierSelect.value) {
        return;
    }
    const row = createItemRow(rowIndex);
    document.getElementById('itemsBody').appendChild(row);
    initializeProductSearch();
    rowIndex++;
    requestAnimationFrame(() => addItemBottomButton.scrollIntoView({ block: 'end', behavior: 'instant' }));
}
addItemBottomButton.addEventListener('click', addItemRow);

// Memasang tindakan saat barang, satuan, harga, atau tombol hapus berubah.
function bindEvents(container = document) {
    container.querySelectorAll('select.product-select').forEach(sel => {
        let previousProductId = sel.value;
        let confirmingDuplicate = false;
        sel.addEventListener('change', async function() {
            const row  = this.closest('tr');
            const nextProductId = this.value;
            window.purchaseSearch.setValue(this, previousProductId);
            if (confirmingDuplicate || nextProductId === previousProductId) return;
            const duplicate = nextProductId && [...document.querySelectorAll('select.product-select')]
                .some(select => select !== this && select.value === nextProductId);
            if (duplicate) {
                confirmingDuplicate = true;
                try {
                    const product = currentProducts().find(item => String(item.id) === nextProductId);
                    const accepted = await window.appDialog.confirm({
                        title: 'Barang Sudah Ada',
                        text: `${product?.name || 'Barang ini'} sudah ada dalam daftar PO. Yakin ingin menambahkannya pada baris terpisah?`,
                        confirmText: 'Ya, Tambahkan',
                        tone: 'danger',
                    });
                    if (!accepted || !row.isConnected) return;
                } finally { confirmingDuplicate = false; }
            }
            window.purchaseSearch.setValue(this, nextProductId);
            previousProductId = nextProductId;
            updateUnitOptions(row);
        });
    });
    container.querySelectorAll('.product-unit-select').forEach(sel => {
        sel.addEventListener('change', function() {
            const row  = this.closest('tr');
            row.querySelector('[name$="[buy_price]"]').value = formatDecimalCurrencyValue(this.options[this.selectedIndex]?.dataset.price ?? 0);
            showPriceSource(row, selectedProduct(row)?.price_source === 'master' ? 'Acuan Master Barang' : 'Harga supplier');
            updateCheaperHint(row);
        });
    });
    container.querySelectorAll('.remove-item').forEach(btn => {
        btn.addEventListener('click', function() {
            if (document.querySelectorAll('.item-row').length > 1) {
                window.purchaseSearch.destroy(this.closest('tr'));
                this.closest('tr').remove();
            }
        });
    });
    container.querySelectorAll('[name$="[buy_price]"]').forEach(input => {
        input.addEventListener('input', () => {
            showPriceSource(input.closest('tr'), 'Harga PO (manual)');
            updateCheaperHint(input.closest('tr'));
        });
    });
}

// Meminta konfirmasi sebelum mengganti supplier dan mengosongkan daftar barang lama.
// Mengembalikan true jika supplier yang aktif sudah sesuai dengan pilihan berikutnya.
async function applySupplierChange(next) {
    window.purchaseSearch.setValue(supplierSelect, activeSupplierId);
    if (next === activeSupplierId) return true;
    if (changingSupplier) return false;
    changingSupplier = true;
    try {
        const populated = [...document.querySelectorAll('select.product-select')].some(select => select.value);
        if (populated) {
            const accepted = await window.appDialog.confirm({ title: 'Ganti Supplier?', text: 'Daftar barang dan harga PO saat ini akan dikosongkan.', confirmText: 'Ganti Supplier', tone: 'danger' });
            if (!accepted) return false;
        }
        window.purchaseSearch.setValue(supplierSelect, next);
        activeSupplierId = next;
        addItemBottomButton.disabled = ! next;
        rowIndex = 0;
        const tbody = document.getElementById('itemsBody');
        window.purchaseSearch.destroy(tbody);
        tbody.innerHTML = '';
        tbody.appendChild(createItemRow(rowIndex));
        initializeProductSearch();
        rowIndex++;
        return true;
    } finally { changingSupplier = false; }
}
supplierSelect.addEventListener('change', () => applySupplierChange(supplierSelect.value));

// Panel "cari barang dulu": menampilkan semua supplier barang beserta harganya, termurah di atas.
const compareProductSelect = document.getElementById('compareProductSelect');
const compareResult = document.getElementById('compareResult');
const compareClearButton = document.getElementById('compareClear');
// Mengosongkan kolom pencarian dan menyembunyikan tabel perbandingan.
function clearComparison() {
    window.purchaseSearch.setValue(compareProductSelect, '');
    showComparison('');
}
compareClearButton.addEventListener('click', clearComparison);
function formatReceiptDate(date) {
    return String(date).split('-').reverse().join('/');
}
function showComparison(productId, scroll = false) {
    const product = productComparisons[productId];
    if (scroll && compareProductSelect.value !== String(productId)) window.purchaseSearch.setValue(compareProductSelect, String(productId));
    compareResult.hidden = !product;
    compareClearButton.hidden = !product;
    if (!product) { compareResult.innerHTML = ''; return; }
    const stock = `<div class="d-flex flex-wrap gap-3 small mb-2"><span>Stok saat ini: <strong class="${product.is_low ? 'text-danger' : ''}">${escapeHtml(product.stock)}</strong></span><span>Minimum: <strong>${escapeHtml(product.min_stock)}</strong></span>${product.is_low ? '<span class="badge bg-warning text-dark">Perlu dipesan</span>' : ''}</div>`;
    if (!product.suppliers.length) {
        compareResult.innerHTML = `${stock}<div class="alert alert-warning mb-0 py-2">Belum ada supplier untuk barang ini. Hubungkan di menu Barang atau Supplier.</div>`;
    } else {
        const rows = product.suppliers.map(supplier => {
            const available = [...supplierSelect.options].some(option => option.value === String(supplier.id));
            const price = supplier.price > 0
                ? `<span class="fw-semibold">${formatRupiah(supplier.price)}</span>${supplier.is_cheapest ? ' <span class="badge bg-success ms-1">Termurah</span>' : ''}`
                : '<span class="text-muted">Belum ada harga</span>';
            const source = supplier.last_receipt_date ? `Penerimaan ${formatReceiptDate(supplier.last_receipt_date)}` : (supplier.price > 0 ? 'Diisi manual' : '—');
            return `<tr class="${supplier.is_cheapest ? 'is-cheapest' : ''}">
                <td class="fw-semibold">${escapeHtml(supplier.name)}</td>
                <td class="text-end text-nowrap">${price}</td>
                <td class="small text-muted">${source}</td>
                <td class="text-end"><button type="button" class="btn btn-sm btn-primary py-0 compare-pick" data-supplier-id="${supplier.id}" ${available ? '' : 'disabled'}>Pilih</button></td>
            </tr>`;
        }).join('');
        compareResult.innerHTML = `${stock}<div class="table-responsive"><table class="table table-sm align-middle mb-0"><thead><tr><th>Supplier</th><th class="text-end">Harga per ${escapeHtml(product.unit || 'satuan beli')}</th><th>Diperbarui dari</th><th></th></tr></thead><tbody>${rows}</tbody></table></div>`;
        compareResult.querySelectorAll('.compare-pick').forEach(button => button.addEventListener('click', () => pickSupplierProduct(button.dataset.supplierId, productId)));
    }
    if (scroll) document.getElementById('supplierComparePanel').scrollIntoView({ block: 'start', behavior: 'smooth' });
}
// Memakai supplier pilihan untuk PO dan memasukkan barang ke baris pertama yang masih kosong.
async function pickSupplierProduct(supplierId, productId) {
    if (!(await applySupplierChange(String(supplierId)))) return;
    const selects = [...document.querySelectorAll('select.product-select')];
    const existing = selects.find(select => select.value === String(productId));
    let row = existing?.closest('tr');
    if (!existing) {
        let target = selects.find(select => !select.value);
        if (!target) {
            addItemRow();
            target = [...document.querySelectorAll('select.product-select')].pop();
        }
        if (target.tomselect) target.tomselect.setValue(String(productId));
        else { target.value = String(productId); target.dispatchEvent(new Event('change')); }
        row = target.closest('tr');
    }
    if (!row) return;
    // Barang sudah masuk daftar PO, jadi pencarian dikosongkan agar siap untuk barang berikutnya.
    clearComparison();
    row.classList.add('is-picked');
    setTimeout(() => row.classList.remove('is-picked'), 1500);
    row.scrollIntoView({ block: 'center', behavior: 'smooth' });
    row.querySelector('[name$="[quantity_ordered]"]').focus({ preventScroll: true });
}
compareProductSelect.addEventListener('change', () => showComparison(compareProductSelect.value));
window.purchaseSearch.attach(compareProductSelect, Object.values(productComparisons));

bindEvents();
// Mengaktifkan pencarian barang sesuai pilihan supplier.
function initializeProductSearch() {
    document.querySelectorAll('select.product-select').forEach(select => {
        select.disabled = !supplierSelect.value;
        window.purchaseSearch.attach(select, currentProducts());
    });
}
document.querySelectorAll('.item-row').forEach(row => {
    if (row.querySelector('select.product-select')?.value) {
        const unitSelect = row.querySelector('.product-unit-select');
        if (!unitSelect.value) updateUnitOptions(row);
        else {
            unitSelect.innerHTML = buildUnitOptions(selectedProduct(row), unitSelect.value);
            showPriceSource(row, {{ Js::from(old('items') ? 'Harga PO (belum disimpan)' : 'Harga PO tersimpan') }});
            updateCheaperHint(row);
        }
    }
});
window.purchaseSearch.attach(supplierSelect);
initializeProductSearch();
const orderForm = supplierSelect.closest('form');
let confirmationAccepted = false;
let confirmingOrder = false;
// Meminta konfirmasi tambahan ketika pengguna memilih Konfirmasi PO.
orderForm.addEventListener('submit', async event => {
    if (confirmationAccepted) return;
    if (confirmingOrder) { event.preventDefault(); return; }
    if (event.submitter?.value !== 'confirm') return;
    event.preventDefault();
    confirmingOrder = true;
    try {
        const accepted = await window.appDialog.confirm({
            title: 'Konfirmasi Purchase Order?',
            text: 'Periksa kembali barang, jumlah, dan harga. Setelah dikonfirmasi, rincian PO tidak dapat diubah dan barang dapat diproses penerimaan.',
            details: [['Supplier', supplierSelect.selectedOptions[0]?.textContent || '-'], ['Jumlah Baris Barang', String(document.querySelectorAll('.item-row').length)]],
            confirmText: 'Ya, Konfirmasi PO',
        });
        if (!accepted || !orderForm.reportValidity()) return;
        confirmationAccepted = true;
        orderForm.requestSubmit(event.submitter);
    } finally { confirmingOrder = false; confirmationAccepted = false; }
});
</script>
@endpush
@endsection
