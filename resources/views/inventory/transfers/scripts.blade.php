<script>
(() => {
const config = window.stockTransferConfig;
const products = config.products;
let activeCatalogCategory = 'all';
// Menyimpan daftar barang yang akan ditransfer, termasuk isian sebelumnya jika ada.
const transferItems = Array.isArray(config.items) ? config.items : Object.values(config.items || {});
const fromLocation = document.getElementById('fromLocation');
const toLocation = document.getElementById('toLocation');
// Menyimpan lokasi asal yang sudah disetujui untuk digunakan pada form.
let acceptedSource = fromLocation.value;
let busy = false;
let stockError = '';
let sourceNotice = '';
const numberFormat = new Intl.NumberFormat('id-ID', { maximumFractionDigits: 4 });

// Mengambil jumlah stok yang boleh ditransfer dari lokasi asal.
function stockAt(product, locationId = acceptedSource) {
    const stock = product.stocks.find(s => String(s.location_id) === String(locationId));
    return Math.max(0, Number(stock ? (product.is_expirable ? stock.sellable_quantity : stock.quantity) : 0));
}

// Memeriksa barang, satuan, jumlah, dan kecukupan stok lalu memberikan pesan jika ada masalah.
function itemProblem(item) {
    const product = products.find(p => p.id == item.product_id);
    if (!product) return 'Barang sudah tidak aktif atau tidak tersedia.';
    const unit = product.product_units.find(u => u.id == item.product_unit_id);
    if (!unit) return 'Pilih satuan yang sesuai dengan barang.';
    const quantity = Number(item.quantity);
    if (!Number.isFinite(quantity) || quantity < 1) return 'Jumlah minimal 1.';
    if (!Number.isInteger(quantity)) return 'Jumlah harus berupa bilangan bulat.';
    if (!acceptedSource) return 'Pilih lokasi asal.';
    const available = stockAt(product);
    if (available <= 0) return 'Stok layak transfer kosong di lokasi asal.';
    if (quantity * Number(unit.conversion_to_base) > available + 0.00001) {
        return `Stok asal kurang. Tersedia ${formatStok(available, product)}.`;
    }
    return batchProblem(item, product);
}

// Mengaktifkan tombol Simpan jika lokasi sudah benar, ada barang, dan tidak ada masalah stok.
function updateTransferState() {
    const invalid = transferItems.filter(item => itemProblem(item)).length;
    const validRoute = acceptedSource && toLocation.value && acceptedSource !== toLocation.value;
    document.getElementById('transferComposer').disabled = busy || !validRoute;
    document.getElementById('saveTransfer').disabled = busy || !!stockError || !validRoute || !transferItems.length || invalid > 0;
    document.getElementById('transferInfoFields').disabled = busy;
    document.getElementById('transferItemsFields').disabled = busy;
    document.getElementById('addTransferItem').disabled = transferItems.length >= 100;
    document.getElementById('transferItemCount').textContent = transferItems.length;
    const origin = fromLocation.selectedOptions[0]?.textContent || '';
    const destination = toLocation.selectedOptions[0]?.textContent || '';
    document.getElementById('transferRoute').textContent = validRoute ? `${origin} \u2192 ${destination}` : 'Lokasi transfer belum lengkap';
    const alert = document.getElementById('transferStockAlert');
    const text = busy ? 'Memproses lokasi dan pemeriksaan stok...' : stockError || (invalid ? `${invalid} barang perlu diperbaiki sebelum transfer disimpan.` : sourceNotice);
    alert.textContent = text;
    alert.className = `alert py-2 ${text ? (stockError || invalid ? 'alert-danger' : 'alert-info') : 'd-none'}`;
    document.getElementById('retryTransferStock').classList.toggle('d-none', !stockError);
}

// Mencegah lokasi tujuan sama dengan asal dan mengosongkan tujuan jika perlu.
function updateDestinationOptions() {
    for (const option of toLocation.options) option.disabled = !!option.value && option.value === acceptedSource;
    if (toLocation.value && toLocation.value === acceptedSource) {
        toLocation.value = '';
        sourceNotice = 'Pilih ulang lokasi tujuan karena sama dengan lokasi asal yang baru.';
    }
}
// Memeriksa stok di lokasi asal yang baru tanpa mengubah jumlah dan satuan barang.
async function refreshSource(locationId) {
    if (busy) return;
    const ids = [...new Set(transferItems.map(item => Number(item.product_id)))];
    const currentProduct = Number(document.getElementById('productSelect').value);
    if (currentProduct && !ids.includes(currentProduct) && ids.length < 100) ids.push(currentProduct);
    if (!locationId) {
        fromLocation.value = acceptedSource = '';
        updateDestinationOptions(); updateSourceProducts(); updateStockInfo(); renderTransferItems(); return;
    }
    busy = true; updateTransferState();
    const abort = new AbortController();
    const timeout = setTimeout(() => abort.abort(), 15000);
    try {
        if (ids.length) {
            const url = new URL(config.availabilityUrl, window.location.origin);
            url.searchParams.set('from_location_id', locationId);
            ids.forEach(id => url.searchParams.append('product_ids[]', id));
            const response = await fetch(url, { headers: { Accept: 'application/json' }, cache: 'no-store', credentials: 'same-origin', signal: abort.signal });
            if (!response.ok) throw new Error('Stock request failed');
            const data = await response.json();
            if (String(data.from_location_id) !== String(locationId) || !Array.isArray(data.products) ||
                data.products.length !== ids.length || ids.some(id => !data.products.some(row => row.id === id)) ||
                data.products.some(row => !Number.isFinite(Number(row.quantity)) || !Number.isFinite(Number(row.sellable_quantity)))) throw new Error('Incomplete stock response');
            for (const row of data.products) {
                const product = products.find(p => p.id === row.id);
                const stock = product.stocks.find(s => String(s.location_id) === String(locationId));
                if (stock) Object.assign(stock, row);
                else product.stocks.push({ ...row, location_id: Number(locationId) });
            }
        }
        // Batch pilihan manual hanya berlaku untuk lokasi asal semula, jadi kembali ke FEFO saat lokasi diganti.
        const sourceChanged = String(locationId) !== String(acceptedSource);
        const resetBatches = sourceChanged && transferItems.some(isManualBatch);
        if (sourceChanged) transferItems.forEach(item => { delete item.batches; });
        fromLocation.value = acceptedSource = String(locationId);
        stockError = '';
        sourceNotice = transferItems.length ? 'Stok seluruh barang sudah diperiksa ulang. Jumlah dan satuan tetap dipertahankan.' + (resetBatches ? ' Pilihan batch dikembalikan ke FEFO.' : '') : '';
        updateDestinationOptions();
        updateSourceProducts();
        updateStockInfo(); renderTransferItems();
    } catch (_) {
        fromLocation.value = acceptedSource;
        stockError = 'Stok terbaru belum dapat diperiksa. Lokasi asal tetap seperti semula. Periksa ulang stok sebelum menyimpan.';
    } finally {
        clearTimeout(timeout); busy = false; updateTransferState();
    }
}

// Mengamankan karakter teks sebelum dimasukkan ke HTML buatan JavaScript.
function escapeHtml(value) {
    return String(value ?? '').replace(/[&<>"']/g, char => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;'
    })[char]);
}

// Mengubah jumlah dasar menjadi tulisan satuan barang yang mudah dibaca.
function formatStok(rawQty, product) {
    if (product.product_units && product.product_units.length) {
        const units = [...product.product_units].sort((a, b) => b.conversion_to_base - a.conversion_to_base);
        let remaining = rawQty;
        const parts = [];

        units.forEach((unit, index) => {
            const conversion = Number(unit.conversion_to_base || 0);
            if (conversion <= 0) return;

            const amount = index === units.length - 1 ? Number((remaining / conversion).toFixed(4)) : Math.floor(remaining / conversion);
            if (amount > 0) {
                parts.push(`${numberFormat.format(amount)} ${unit.name}`);
                remaining = remaining % conversion;
            }
        });

        return parts.length ? parts.join(' ') : `0 ${units[units.length - 1].name}`;
    }

    if (product.can_retail && product.conversion_factor > 0) {
        const whole = Math.floor(rawQty / product.conversion_factor);
        const sisa  = Math.round(rawQty % product.conversion_factor);
        return sisa > 0
            ? `${whole} ${product.unit_name_buy} ${sisa} ${product.unit_name_retail}`
            : `${whole} ${product.unit_name_buy}`;
    }
    return `${rawQty.toFixed(2)} ${product.unit_name_buy}`;
}

// Mengubah tanggal YYYY-MM-DD menjadi dd/mm/yyyy.
function formatExpiryDate(date) {
    if (!date) return 'Tanpa tanggal';
    const [year, month, day] = String(date).split('-');
    return `${day}/${month}/${year}`;
}

// Mengambil batch layak transfer di lokasi asal, sudah urut FEFO dari server.
function batchesAt(product) {
    const stock = product.stocks.find(s => String(s.location_id) === String(acceptedSource));
    return product.is_expirable && stock && Array.isArray(stock.batches) ? stock.batches : [];
}

// Menghitung kebutuhan transfer dalam satuan dasar, atau NaN jika jumlah/satuan belum valid.
function requiredBaseQuantity(item, product) {
    const unit = product.product_units.find(u => u.id == item.product_unit_id);
    const quantity = Number(item.quantity);
    return unit && Number.isFinite(quantity) && quantity > 0 ? quantity * Number(unit.conversion_to_base) : NaN;
}

// Petugas memilih batch sendiri jika rincian memiliki daftar batch.
function isManualBatch(item) {
    return Array.isArray(item.batches) && item.batches.length > 0;
}

// Mengambil satuan transfer pada rincian beserta konversinya ke satuan dasar.
function transferUnit(item, product) {
    return product.product_units.find(u => u.id == item.product_unit_id) || null;
}

// Menghitung berapa satuan transfer utuh yang bisa diambil dari satu batch.
function batchCapacity(batch, unit) {
    const conversion = Number(unit?.conversion_to_base || 1);
    return Math.floor(Number(batch.quantity) / conversion + 0.000001);
}

// Mengambil jumlah batch pilihan petugas (dalam satuan transfer) untuk satu batch.
function selectedBatchQuantity(item, batchId) {
    const row = (item.batches || []).find(batch => String(batch.stock_batch_id) === String(batchId));
    return row ? Number(row.quantity) || 0 : 0;
}

// Mengisi jumlah batch pilihan petugas (dalam satuan transfer).
function setBatchQuantity(item, batchId, quantity) {
    const row = item.batches.find(batch => String(batch.stock_batch_id) === String(batchId));
    if (row) row.quantity = quantity;
    else item.batches.push({ stock_batch_id: Number(batchId), quantity });
}

// Membagi kebutuhan dasar ke batch sesuai FEFO, sama seperti pemindahan stok di server.
function fefoAllocation(batches, need) {
    let remaining = Number.isFinite(need) ? need : 0;
    return batches.map(batch => {
        const quantity = Math.max(0, Math.min(Number(batch.quantity), remaining));
        remaining -= quantity;
        return { batch, quantity };
    });
}

// Membuat isian awal pilihan batch dalam satuan transfer utuh sesuai urutan FEFO.
function fefoBatchSelection(item, product) {
    const unit = transferUnit(item, product);
    let remaining = Math.max(0, Math.floor(Number(item.quantity) || 0));
    return batchesAt(product).map(batch => {
        const quantity = Math.min(batchCapacity(batch, unit), remaining);
        remaining -= quantity;
        return { stock_batch_id: batch.id, quantity };
    });
}

// Menyesuaikan pilihan batch saat jumlah transfer berubah: tambahan diambil dari batch yang sudah dipilih lalu batch FEFO berikutnya,
// pengurangan diambil dari batch dengan kedaluwarsa paling jauh lebih dulu.
function rebalanceBatchSelection(item, product) {
    const target = Number(item.quantity);
    if (!isManualBatch(item) || !Number.isInteger(target) || target < 0) return;
    const unit = transferUnit(item, product);
    const batches = batchesAt(product);
    let difference = target - batches.reduce((sum, batch) => sum + selectedBatchQuantity(item, batch.id), 0);
    if (difference > 0) {
        const chosen = batches.filter(batch => selectedBatchQuantity(item, batch.id) > 0);
        const others = batches.filter(batch => selectedBatchQuantity(item, batch.id) <= 0);
        for (const batch of [...chosen, ...others]) {
            if (difference <= 0) break;
            const current = selectedBatchQuantity(item, batch.id);
            const added = Math.max(0, Math.min(batchCapacity(batch, unit) - current, difference));
            if (added > 0) { setBatchQuantity(item, batch.id, current + added); difference -= added; }
        }
    } else if (difference < 0) {
        for (const batch of [...batches].reverse()) {
            if (difference >= 0) break;
            const current = selectedBatchQuantity(item, batch.id);
            const removed = Math.min(current, -difference);
            if (removed > 0) { setBatchQuantity(item, batch.id, current - removed); difference += removed; }
        }
    }
}

// Menentukan batch yang akan dipindahkan dalam satuan dasar: pilihan manual atau FEFO.
function itemAllocation(item, product) {
    const batches = batchesAt(product);
    const conversion = Number(transferUnit(item, product)?.conversion_to_base || 1);
    return isManualBatch(item)
        ? batches.map(batch => ({ batch, quantity: selectedBatchQuantity(item, batch.id) * conversion }))
        : fefoAllocation(batches, requiredBaseQuantity(item, product));
}

// Menyusun teks singkat batch yang dipindahkan, misalnya "Exp 20/12/2026 (4 Pcs), 01/03/2027 (1 Pcs)".
function expiryPreviewText(item, product) {
    const used = itemAllocation(item, product).filter(entry => entry.quantity > 0.00001);
    if (!used.length) return '';
    if (used.length === 1) return `Exp ${formatExpiryDate(used[0].batch.expired_date)}`;
    return 'Exp ' + used.map(entry => `${formatExpiryDate(entry.batch.expired_date)} (${formatStok(entry.quantity, product)})`).join(', ');
}

// Mengingatkan jika pilihan manual melewati batch yang lebih dekat kedaluwarsa (tidak melarang).
function skippedNearerBatch(item, product) {
    if (!isManualBatch(item)) return '';
    const unit = transferUnit(item, product);
    const batches = batchesAt(product);
    const expiryKey = batch => batch.expired_date || '9999-12-31';
    const used = batches.filter(batch => selectedBatchQuantity(item, batch.id) > 0);
    if (!used.length) return '';
    const latestUsed = used.map(expiryKey).sort().pop();
    // Batch dianggap terlewat jika masih ada sisa stok yang lebih dekat kedaluwarsa dari batch yang dipilih.
    const conversion = Number(unit?.conversion_to_base || 1);
    const leftover = batch => Number(batch.quantity) - selectedBatchQuantity(item, batch.id) * conversion;
    const skipped = batches.find(batch => expiryKey(batch) < latestUsed && leftover(batch) > 0.00001);
    if (!skipped) return '';
    const origin = fromLocation.selectedOptions[0]?.textContent || 'lokasi asal';
    if (batchCapacity(skipped, unit) - selectedBatchQuantity(item, skipped.id) > 0) {
        return `Masih ada batch Exp ${formatExpiryDate(skipped.expired_date)} di ${origin} yang lebih dekat kedaluwarsa dan belum dipindahkan.`;
    }
    // Sisa kurang dari satu satuan transfer hanya bisa ikut dipindahkan dengan satuan yang lebih kecil.
    const baseUnit = [...product.product_units].sort((x, y) => x.conversion_to_base - y.conversion_to_base)[0];
    return `Masih ada ${formatStok(leftover(skipped), product)} Exp ${formatExpiryDate(skipped.expired_date)} di ${origin} yang lebih dekat kedaluwarsa. Pakai satuan ${baseUnit?.name || 'terkecil'} untuk ikut memindahkannya.`;
}

// Menulis jumlah dalam satuan transfer beserta konversinya, misalnya "50 Botol (1 Dus 2 Botol)".
function unitQuantityText(quantity, unit, product) {
    const plain = `${numberFormat.format(quantity)} ${unit?.name || ''}`.trim();
    if (!unit || !Number.isFinite(quantity)) return plain;
    const converted = formatStok(quantity * Number(unit.conversion_to_base || 1), product);
    return converted === plain ? plain : `${plain} (${converted})`;
}

// Menyusun status total batch: cukup satu angka jika sudah pas, atau selisihnya jika kurang/lebih.
function batchTotalStatus(item, product) {
    const unit = transferUnit(item, product);
    const chosen = batchesAt(product).reduce((sum, batch) => sum + selectedBatchQuantity(item, batch.id), 0);
    const need = Number(item.quantity);
    if (!Number.isFinite(need)) return { text: `Dipilih ${unitQuantityText(chosen, unit, product)}`, matched: false };
    if (Math.abs(chosen - need) < 0.0001) return { text: `✓ ${unitQuantityText(chosen, unit, product)}`, matched: true };
    const difference = `${numberFormat.format(Math.abs(need - chosen))} ${unit?.name || ''}`.trim();
    return { text: `Dipilih ${unitQuantityText(chosen, unit, product)}, ${chosen < need ? 'kurang' : 'lebih'} ${difference}`, matched: false };
}

// Memeriksa pilihan batch manual terhadap stok batch dan jumlah transfer.
function batchProblem(item, product) {
    if (!isManualBatch(item)) return '';
    const unit = transferUnit(item, product);
    if (!unit) return '';
    const batches = batchesAt(product);
    const missing = item.batches.some(row => Number(row.quantity) > 0 && !batches.some(batch => String(batch.id) === String(row.stock_batch_id)));
    if (missing) return 'Batch pilihan sudah tidak tersedia. Klik "Kembali ke FEFO" lalu pilih ulang.';
    const baseUnit = [...product.product_units].sort((a, b) => a.conversion_to_base - b.conversion_to_base)[0];
    for (const batch of batches) {
        const quantity = selectedBatchQuantity(item, batch.id);
        if (quantity < 0 || !Number.isInteger(quantity)) return `Jumlah batch harus bilangan bulat ${unit.name}.`;
        const capacity = batchCapacity(batch, unit);
        if (quantity > capacity) {
            return Number(unit.conversion_to_base) > 1 && baseUnit && baseUnit.id !== unit.id
                ? `Batch Exp ${formatExpiryDate(batch.expired_date)} hanya cukup untuk ${capacity} ${unit.name}. Pakai satuan ${baseUnit.name} untuk mengambil sisanya.`
                : `Batch Exp ${formatExpiryDate(batch.expired_date)} hanya tersedia ${capacity} ${unit.name}.`;
        }
    }
    const need = Number(item.quantity);
    const total = batches.reduce((sum, batch) => sum + selectedBatchQuantity(item, batch.id), 0);
    if (Number.isFinite(need) && total !== need) {
        return `Total batch dipilih ${unitQuantityText(total, unit, product)}, harus ${unitQuantityText(need, unit, product)}.`;
    }
    return '';
}

// Memperbarui teks kedaluwarsa, peringatan, isian, dan total batch tanpa membuat ulang baris agar fokus input tetap.
function renderExpiryInfo() {
    document.querySelectorAll('#transferItems tr[data-index]').forEach(row => {
        const item = transferItems[Number(row.dataset.index)];
        const product = products.find(p => p.id == item?.product_id);
        const preview = row.querySelector('[data-expiry-preview]');
        if (!product || !preview) return;
        const text = expiryPreviewText(item, product);
        preview.textContent = text;
        preview.classList.toggle('d-none', !text);
        const warning = row.querySelector('[data-expiry-warning]');
        const warningText = skippedNearerBatch(item, product);
        warning.textContent = warningText;
        warning.classList.toggle('d-none', !warningText);
        const picker = document.querySelector(`#transferItems [data-batch-index="${row.dataset.index}"]`);
        if (!picker) return;
        picker.querySelectorAll('.batch-quantity').forEach(input => {
            if (input !== document.activeElement) input.value = selectedBatchQuantity(item, input.dataset.batchId);
        });
        const status = batchTotalStatus(item, product);
        const total = picker.querySelector('[data-batch-total]');
        total.textContent = status.text;
        total.className = status.matched ? 'text-success fw-semibold' : 'text-danger fw-semibold';
    });
}

// Menampilkan daftar batch di lokasi asal dengan isian jumlah yang diambil dalam satuan transfer.
function batchPickerRow(item, product, index) {
    const unit = transferUnit(item, product);
    const rows = batchesAt(product).map((batch, position) => `<tr>
        <td>${escapeHtml(formatExpiryDate(batch.expired_date))}<input type="hidden" name="items[${index}][batches][${position}][stock_batch_id]" value="${escapeHtml(batch.id)}"></td>
        <td class="text-end">${escapeHtml(formatStok(Number(batch.quantity), product))}</td>
        <td style="width:170px"><div class="input-group input-group-sm">
            <input type="number" class="form-control batch-quantity" data-batch-id="${escapeHtml(batch.id)}" name="items[${index}][batches][${position}][quantity]" value="${escapeHtml(selectedBatchQuantity(item, batch.id))}" min="0" max="${escapeHtml(batchCapacity(batch, unit))}" step="1" aria-label="Jumlah diambil dari batch kedaluwarsa ${escapeHtml(formatExpiryDate(batch.expired_date))}">
            <span class="input-group-text">${escapeHtml(unit?.name || '')}</span></div></td>
    </tr>`).join('');
    return `<tr class="transfer-batch-row" data-batch-index="${index}"><td colspan="5">
        <div class="transfer-batch-picker">
            <div class="d-flex flex-wrap justify-content-between gap-2 mb-2 small"><span class="fw-semibold">Pilih batch ${escapeHtml(product.name)}</span><span class="text-muted" data-batch-total></span></div>
            <table class="table table-sm mb-0"><thead><tr><th>Kedaluwarsa</th><th class="text-end">Tersedia</th><th>Ambil</th></tr></thead><tbody>${rows}</tbody></table>
        </div>
    </td></tr>`;
}

// Mengambil jumlah stok yang ditampilkan pada pilihan barang.
function productStockTotal(product) {
    return stockAt(product);
}
// Mengambil daftar produk yang memiliki stok layak transfer di lokasi asal
function sourceProducts() {
    return acceptedSource ? products.filter(product => stockAt(product) > 0) : [];
}
// Memperbarui pilihan barang sesuai stok di lokasi asal yang dipilih.
function updateSourceProducts() {
    const selected = products.find(product => product.id == document.getElementById('productSelect').value);
    if (selected && (!acceptedSource || stockAt(selected) <= 0)) {
        document.getElementById('productSearch').value = '';
        clearProductSelection();
    }
    closeProductResults();
    activeCatalogCategory = 'all';
    renderCatalogCategories();
    renderCatalogProducts();
    const origin = fromLocation.selectedOptions[0]?.textContent || '';
    document.getElementById('transferProductCatalogInfo').textContent = acceptedSource
        ? `Hanya barang dengan stok layak transfer di ${origin}. Cari berdasarkan nama atau barcode.`
        : 'Pilih lokasi asal terlebih dahulu.';
}

// Mencari barang berdasarkan nama atau barcode dari stok yang tersedia di lokasi asal.
function matchingProducts(query, limit = 8) {
    const keyword = query.trim().toLowerCase();
    const available = sourceProducts();
    const matches = keyword
        ? available.filter(product =>
            String(product.name || '').toLowerCase().includes(keyword) ||
            String(product.barcode || '').toLowerCase().includes(keyword)
        )
        : available;

    return matches.slice(0, limit);
}

// Menutup dan membersihkan daftar hasil pencarian barang.
function closeProductResults() {
    const productResults = document.getElementById('productResults');
    productResults.classList.add('d-none');
    productResults.innerHTML = '';
}

// Menampilkan pilihan barang yang cocok dengan pencarian.
function renderProductResults() {
    const productSearch = document.getElementById('productSearch');
    const productResults = document.getElementById('productResults');
    const matches = matchingProducts(productSearch.value);

    productResults.classList.remove('d-none');
    if (!matches.length) {
        productResults.innerHTML = '<div class="transfer-product-empty">Tidak ada barang dengan stok layak transfer yang sesuai di lokasi asal.</div>';
        return;
    }

    productResults.innerHTML = matches.map(product => `
        <button type="button" class="transfer-product-result" data-product-id="${escapeHtml(product.id)}">
            <span class="transfer-product-name">${escapeHtml(product.name)}</span>
            <span class="transfer-product-meta">${product.barcode ? `Barcode: ${escapeHtml(product.barcode)}` : 'Tanpa barcode'}</span>
        </button>
    `).join('');
}

// Menyimpan ID barang pilihan lalu memperbarui satuan dan informasi stoknya.
function chooseProduct(product) {
    const productSelect = document.getElementById('productSelect');
    const productSearch = document.getElementById('productSearch');
    if (!product || busy || !acceptedSource || stockAt(product) <= 0) return;

    productSelect.value = product.id;
    productSearch.value = product.name;
    productSearch.setCustomValidity('');
    closeProductResults();
    productSelect.dispatchEvent(new Event('change', { bubbles: true }));
}

// Membatalkan pilihan barang dan meminta pengguna memilih kembali dari daftar pencarian.
function clearProductSelection() {
    const productSelect = document.getElementById('productSelect');
    const productSearch = document.getElementById('productSearch');
    productSelect.value = '';
    productSearch.setCustomValidity(productSearch.value.trim() ? 'Pilih barang dari daftar pencarian.' : '');
    productSelect.dispatchEvent(new Event('change', { bubbles: true }));
}

// Memilih barang jika teks sama persis dengan nama atau barcode yang tersedia di asal.
function selectProductFromSearch() {
    const productSearch = document.getElementById('productSearch');
    const query = productSearch.value.trim().toLowerCase();
    const product = sourceProducts().find(p =>
        String(p.name || '').trim().toLowerCase() === query ||
        String(p.barcode || '').trim().toLowerCase() === query
    );

    if (product) {
        chooseProduct(product);
    } else if (query) {
        clearProductSelection();
    }
}

// Menampilkan pilihan satuan, jumlah stok, dan isi per satuan untuk barang yang dipilih.
function updateStockInfo() {
    const productId  = document.getElementById('productSelect').value;
    const locationId = document.getElementById('fromLocation').value;
    const infoEl     = document.getElementById('stockInfo');
    const unitSelect = document.getElementById('unitSelect');
    const qtyHelp    = document.getElementById('qtyHelp');

    if (!productId) {
        infoEl.textContent = '';
        unitSelect.innerHTML = '<option value="stored">unit</option>';
        qtyHelp.textContent = '';
        updateQuantityLimit();
        return;
    }

    const product = products.find(p => p.id == productId);
    if (!product) return;

    const previousUnit = unitSelect.value;
    unitSelect.innerHTML = '';
    if (product.product_units && product.product_units.length) {
        product.product_units.forEach(unit => {
            const option = new Option(unit.name, unit.id);
            option.dataset.conversion = unit.conversion_to_base;
            unitSelect.add(option);
        });
    } else {
        unitSelect.add(new Option(product.unit_name_buy, 'stored'));
    }
    if ([...unitSelect.options].some(option => option.value === previousUnit)) {
        unitSelect.value = previousUnit;
    }

    if (!locationId) {
        infoEl.textContent = '';
        qtyHelp.textContent = '';
        updateQuantityLimit();
        return;
    }

    const stock = product.stocks.find(s => s.location_id == locationId);
    const rawQty = stock ? (product.is_expirable ? stock.sellable_quantity : stock.quantity) : 0;

    const displayStok = formatStok(rawQty, product);
    infoEl.textContent = product.is_expirable
        ? `Stok layak transfer: ${displayStok}`
        : `Stok tersedia: ${displayStok}`;

    const selectedUnit = product.product_units?.find(unit => String(unit.id) === String(unitSelect.value));
    const baseUnit = product.product_units?.find(unit => unit.is_base_unit) || product.product_units?.[product.product_units.length - 1];
    if (selectedUnit && baseUnit && selectedUnit.conversion_to_base > 1) {
        qtyHelp.textContent = `1 ${selectedUnit.name} = ${selectedUnit.conversion_to_base.toLocaleString('id-ID')} ${baseUnit.name}. Pilih satuan sesuai jumlah yang ditransfer.`;
    } else {
        qtyHelp.textContent = '';
    }

    updateQuantityLimit();
}

// Menghitung jumlah maksimal yang bisa ditransfer sesuai stok dan satuan yang dipilih.
function updateQuantityLimit() {
    const product = products.find(p => p.id == document.getElementById('productSelect').value);
    const stock = product?.stocks.find(s => s.location_id == document.getElementById('fromLocation').value);
    const qtyInput = document.getElementById('qtyInput');
    if (!product || !document.getElementById('fromLocation').value) { qtyInput.removeAttribute('max'); return; }

    const selectedUnit = product.product_units?.find(unit => String(unit.id) === String(document.getElementById('unitSelect').value));
    const conversion = selectedUnit ? Number(selectedUnit.conversion_to_base || 1) : 1;
    const availableQty = stock ? (product.is_expirable ? stock.sellable_quantity : stock.quantity) : 0;
    const maxQty = availableQty / conversion;
    qtyInput.max = maxQty;
    qtyInput.step = '1';
}

// Membuat tombol kategori dari barang yang tersedia di lokasi asal.
function renderCatalogCategories() {
    const categories = [...new Map(sourceProducts().map(product => [
        String(product.category_id ?? 'uncategorized'),
        product.category_name || 'Tanpa Kategori'
    ])).entries()];

    document.getElementById('catalogCategories').innerHTML = [
        `<button type="button" class="nav-link active" data-category="all">Semua</button>`,
        ...categories.map(([id, name]) =>
            `<button type="button" class="nav-link" data-category="${escapeHtml(id)}">${escapeHtml(name)}</button>`
        )
    ].join('');
}

// Menampilkan kartu barang sesuai kategori, pencarian, dan stok asal.
function renderCatalogProducts() {
    const query = document.getElementById('catalogSearch').value.trim().toLowerCase();
    const filtered = sourceProducts().filter(product => {
        const categoryId = String(product.category_id ?? 'uncategorized');
        const matchesCategory = activeCatalogCategory === 'all' || categoryId === activeCatalogCategory;
        const matchesSearch = !query || String(product.name || '').toLowerCase().includes(query) ||
            String(product.barcode || '').toLowerCase().includes(query);
        return matchesCategory && matchesSearch;
    });

    document.getElementById('catalogProducts').innerHTML = filtered.map(product => `
        <div class="col-md-6 col-lg-4">
            <button type="button" class="transfer-catalog-product w-100" data-product-id="${escapeHtml(product.id)}">
                <div class="d-flex flex-column align-items-start gap-1 mb-2">
                    <span class="product-name text-break">${escapeHtml(product.name)}</span>
                    <span class="badge bg-light text-secondary border text-wrap text-start mw-100">${escapeHtml(product.category_name || 'Tanpa Kategori')}</span>
                </div>
                <div class="small text-muted mb-2">${product.barcode ? `Barcode: ${escapeHtml(product.barcode)}` : 'Tanpa barcode'}</div>
                <div class="d-flex justify-content-between align-items-end">
                    <span class="small text-muted">${product.is_expirable ? 'Stok layak transfer' : 'Stok tersedia'}</span>
                    <span class="small text-success">${escapeHtml(formatStok(productStockTotal(product), product))}</span>
                </div>
            </button>
        </div>
    `).join('');

    document.getElementById('catalogEmpty').classList.toggle('d-none', filtered.length > 0);
}

document.getElementById('productSearch').addEventListener('input', function() {
    const query = this.value.trim().toLowerCase();
    const product = sourceProducts().find(p =>
        String(p.name || '').trim().toLowerCase() === query ||
        String(p.barcode || '').trim().toLowerCase() === query
    );

    if (product) {
        chooseProduct(product);
        return;
    }

    clearProductSelection();
    if (query) {
        renderProductResults();
    } else {
        closeProductResults();
    }
});
document.getElementById('productSearch').addEventListener('focus', renderProductResults);
document.getElementById('productSearch').addEventListener('blur', () => setTimeout(closeProductResults, 120));
document.getElementById('productSearch').addEventListener('change', selectProductFromSearch);
document.getElementById('productSearch').addEventListener('keydown', function(event) {
    if (event.key !== 'Enter') return;
    const firstResult = document.getElementById('productResults').querySelector('[data-product-id]');
    if (!firstResult || document.getElementById('productResults').classList.contains('d-none')) return;
    event.preventDefault();
    chooseProduct(products.find(p => p.id == firstResult.dataset.productId));
});
document.getElementById('productResults').addEventListener('mousedown', event => event.preventDefault());
document.getElementById('productResults').addEventListener('click', function(event) {
    const button = event.target.closest('[data-product-id]');
    if (!button) return;
    chooseProduct(products.find(p => p.id == button.dataset.productId));
});
document.getElementById('openProductCatalog').addEventListener('click', function() {
    activeCatalogCategory = 'all';
    document.getElementById('catalogSearch').value = '';
    renderCatalogCategories();
    renderCatalogProducts();
    bootstrap.Modal.getOrCreateInstance(document.getElementById('transferProductCatalogModal')).show();
    document.getElementById('transferProductCatalogModal').addEventListener('shown.bs.modal', () => {
        document.getElementById('catalogSearch').focus();
    }, { once: true });
});
document.getElementById('catalogSearch').addEventListener('input', renderCatalogProducts);
document.getElementById('catalogCategories').addEventListener('click', function(event) {
    const button = event.target.closest('[data-category]');
    if (!button) return;
    activeCatalogCategory = button.dataset.category;
    this.querySelectorAll('.nav-link').forEach(tab => tab.classList.toggle('active', tab === button));
    renderCatalogProducts();
});
document.getElementById('catalogProducts').addEventListener('click', function(event) {
    const button = event.target.closest('[data-product-id]');
    if (!button) return;
    chooseProduct(products.find(p => p.id == button.dataset.productId));
    bootstrap.Modal.getInstance(document.getElementById('transferProductCatalogModal')).hide();
});

document.getElementById('productSelect').addEventListener('change', updateStockInfo);
// Meminta konfirmasi jika sudah ada rincian sebelum mencoba mengganti lokasi asal.
fromLocation.addEventListener('change', async () => {
    const candidate = fromLocation.value;
    fromLocation.value = acceptedSource;
    if (busy || candidate === acceptedSource) return;
    busy = true;
    updateTransferState();
    let accepted = false;
    try {
        accepted = !transferItems.length || await window.appDialog.confirm({
            title: 'Ganti lokasi asal transfer?',
            text: 'Seluruh barang akan memakai lokasi asal yang baru. Stok setiap barang diperiksa ulang; jumlah dan satuan tidak diubah.',
            confirmText: 'Ganti dan Periksa Stok',
            details: [['Asal semula', [...fromLocation.options].find(o => o.value === acceptedSource)?.textContent || '-'],
                ['Asal baru', [...fromLocation.options].find(o => o.value === candidate)?.textContent || 'Belum dipilih'], ['Jumlah jenis barang', String(transferItems.length)]]
        });
    } finally {
        busy = false; updateTransferState();
    }
    if (accepted) await refreshSource(candidate);
});

toLocation.addEventListener('change', () => { sourceNotice = ''; updateTransferState(); });
document.getElementById('retryTransferStock').addEventListener('click', () => refreshSource(acceptedSource));
document.getElementById('unitSelect').addEventListener('change', function() {
    updateStockInfo();
    updateQuantityLimit();
});
const initialProduct = products.find(p => p.id == document.getElementById('productSelect').value);
if (initialProduct) {
    document.getElementById('productSearch').value = initialProduct.name;
}
updateStockInfo();

// Menandai barang yang bermasalah dan menampilkan pesan kesalahannya.
function validateTransferRows() {
    document.querySelectorAll('#transferItems tr[data-index]').forEach(row => {
        const item = transferItems[Number(row.dataset.index)];
        const problem = itemProblem(item);
        row.classList.toggle('table-danger', !!problem);
        row.querySelector('[data-item-problem]').textContent = problem;
        const input = row.querySelector('.item-quantity');
        if (input) input.setCustomValidity(problem);
    });
    renderExpiryInfo();
    updateTransferState();
}

// Menampilkan daftar barang beserta jumlah, satuan, dan tombol hapus.
function renderTransferItems() {
    document.getElementById('transferItems').innerHTML = transferItems.map((item, index) => {
        const product = products.find(p => p.id == item.product_id);
        const remove = `<button type="button" class="btn btn-outline-danger remove-item" title="Hapus barang" aria-label="Hapus ${escapeHtml(product?.name || 'barang tidak tersedia')}"><i class="bi bi-trash"></i></button>`;
        if (!product) return `<tr data-index="${index}"><td colspan="4">Barang tidak tersedia<div class="small text-danger" data-item-problem></div></td><td>${remove}</td></tr>`;
        const available = stockAt(product);
        const unit = product.product_units.find(u => u.id == item.product_unit_id);
        const max = acceptedSource ? `max="${Number((available / Number(unit?.conversion_to_base || 1)).toFixed(4))}"` : '';
        const manual = isManualBatch(item);
        // Barang berkedaluwarsa menampilkan batch yang akan dipindahkan dan tautan untuk memilih batch sendiri.
        const expiry = batchesAt(product).length ? `<div class="transfer-expiry-preview d-none" data-expiry-preview></div>
            <div class="small text-warning-emphasis fw-normal d-none" data-expiry-warning></div>
            <button type="button" class="btn btn-link btn-sm p-0 fw-normal toggle-batch">${manual ? 'Kembali ke FEFO' : 'Pilih batch'}</button>` : '';
        return `<tr data-index="${index}">
            <td class="fw-semibold">${escapeHtml(product.name)}<input type="hidden" name="items[${index}][product_id]" value="${escapeHtml(product.id)}">${expiry}<div class="small text-danger fw-normal" data-item-problem></div></td>
            <td class="small">${acceptedSource ? escapeHtml(formatStok(available, product)) : '-'}</td>
            <td><input aria-label="Jumlah ${escapeHtml(product.name)}" type="number" class="form-control item-quantity" name="items[${index}][quantity]" value="${escapeHtml(item.quantity)}" min="1" step="1" ${max} required></td>
            <td><select aria-label="Satuan ${escapeHtml(product.name)}" class="form-select item-unit" name="items[${index}][product_unit_id]" required>${!unit ? '<option value="">Pilih satuan</option>' : ''}${product.product_units.map(u => `<option value="${escapeHtml(u.id)}" ${u.id == item.product_unit_id ? 'selected' : ''}>${escapeHtml(u.name)}</option>`).join('')}</select></td>
            <td>${remove}</td>
        </tr>${manual && batchesAt(product).length ? batchPickerRow(item, product, index) : ''}`;
    }).join('');
    document.getElementById('transferItemsEmpty').classList.toggle('d-none', transferItems.length > 0);
    validateTransferRows();
}

// Menambahkan barang ke daftar setelah memeriksa pilihan, jumlah, satuan, dan barang yang sudah ada.
function addTransferItem() {
    if (busy || !acceptedSource || !toLocation.value || toLocation.value === acceptedSource) return false;
    if (transferItems.length >= 100) {
        window.appDialog.notice({ title: 'Batas barang transfer', text: 'Maksimal 100 jenis barang dalam satu transfer.' });
        return false;
    }
    const product = products.find(p => p.id == document.getElementById('productSelect').value);
    const search = document.getElementById('productSearch');
    const qty = document.getElementById('qtyInput');
    if (!product) {
        search.setCustomValidity('Pilih barang dari daftar pencarian.');
        search.reportValidity();
        return false;
    }
    if (transferItems.some(item => item.product_id == product.id)) {
        search.setCustomValidity('Barang sudah ditambahkan. Ubah jumlah pada daftar barang.');
        search.reportValidity();
        return false;
    }
    const unitId = document.getElementById('unitSelect').value;
    if (!product.product_units.some(unit => unit.id == unitId)) {
        search.setCustomValidity('Barang belum memiliki satuan transfer.');
        search.reportValidity();
        return false;
    }
    if (!qty.value || !qty.checkValidity()) { qty.reportValidity(); return false; }
    transferItems.push({ product_id: product.id, quantity: qty.value, product_unit_id: unitId });
    search.value = '';
    clearProductSelection();
    qty.value = '1';
    renderTransferItems();
    return true;
}

document.getElementById('addTransferItem').addEventListener('click', addTransferItem);
document.getElementById('transferItems').addEventListener('input', event => {
    const batchRow = event.target.closest('[data-batch-index]');
    if (batchRow && event.target.classList.contains('batch-quantity')) {
        // Mengubah isian batch hanya mengatur pembagian; jumlah transfer tidak ikut berubah.
        setBatchQuantity(transferItems[Number(batchRow.dataset.batchIndex)], event.target.dataset.batchId, event.target.value);
        validateTransferRows();
        return;
    }
    const row = event.target.closest('[data-index]');
    if (row && event.target.classList.contains('item-quantity')) {
        const item = transferItems[row.dataset.index];
        item.quantity = event.target.value;
        // Pilihan batch manual otomatis menyesuaikan jumlah transfer yang baru.
        const product = products.find(p => p.id == item.product_id);
        if (product) rebalanceBatchSelection(item, product);
        validateTransferRows();
    }
});
document.getElementById('transferItems').addEventListener('change', event => {
    const row = event.target.closest('[data-index]');
    if (row && event.target.classList.contains('item-unit')) {
        const item = transferItems[row.dataset.index];
        item.product_unit_id = event.target.value;
        // Isian batch memakai satuan transfer, jadi dihitung ulang sesuai FEFO saat satuan diganti.
        const product = products.find(p => p.id == item.product_id);
        if (product && isManualBatch(item)) item.batches = fefoBatchSelection(item, product);
        renderTransferItems();
    }
});
document.getElementById('transferItems').addEventListener('click', event => {
    const toggle = event.target.closest('.toggle-batch');
    if (toggle) {
        // Membuka pilihan batch dengan isian awal sesuai FEFO, atau kembali ke FEFO otomatis.
        const item = transferItems[Number(toggle.closest('[data-index]').dataset.index)];
        const product = products.find(p => p.id == item.product_id);
        if (isManualBatch(item)) delete item.batches;
        else item.batches = fefoBatchSelection(item, product);
        renderTransferItems();
        return;
    }
    const button = event.target.closest('.remove-item');
    if (!button) return;
    transferItems.splice(Number(button.closest('[data-index]').dataset.index), 1);
    renderTransferItems();
});
// Mencegah penyimpanan jika pemeriksaan stok gagal atau masih ada barang yang bermasalah.
document.getElementById('transferForm').addEventListener('submit', event => {
    if (busy || stockError || transferItems.some(item => itemProblem(item))) {
        event.preventDefault(); validateTransferRows(); return;
    }
    if (document.getElementById('productSearch').value.trim() && !addTransferItem()) {
        event.preventDefault();
        return;
    }
    if (!transferItems.length) {
        event.preventDefault();
        const search = document.getElementById('productSearch');
        search.setCustomValidity('Tambahkan minimal satu barang untuk ditransfer.');
        search.reportValidity();
    }
});
renderTransferItems();
updateDestinationOptions();
updateSourceProducts();
updateTransferState();
if (acceptedSource && transferItems.length) refreshSource(acceptedSource);
})();
</script>
