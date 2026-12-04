import { readFileSync } from 'node:fs';
import vm from 'node:vm';
import assert from 'node:assert/strict';
import test from 'node:test';

const view = readFileSync(new URL('../../resources/views/sale/form.blade.php', import.meta.url), 'utf8');
const formatter = view.slice(view.indexOf('function formatStok('), view.indexOf('function buildLocationOptions('));
const expiry = view.slice(view.indexOf('function formatExpiryDate('), view.indexOf('// Memeriksa kebutuhan gabungan per lokasi'));

// Kasir menjual barang kedaluwarsa: batch tampil sesuai FEFO, sama dengan urutan pengurangan stok di server.
function fixture(rows) {
    const product = {
        id: 1, is_expirable: true,
        product_units: [{ id: 1, unit_name: 'Pcs', conversion_to_base: 1 }, { id: 2, unit_name: 'Dus', conversion_to_base: 12 }],
        stocks: [
            { location_id: 1, quantity: 30, batches: [
                { id: 7, expired_date: '2026-12-20', quantity: 12 },
                { id: 8, expired_date: '2027-02-01', quantity: 18 },
            ] },
            { location_id: 2, quantity: 5, batches: [{ id: 9, expired_date: null, quantity: 5 }] },
        ],
    };
    const domRows = rows.map(({ unitId, sources }) => {
        const preview = { textContent: '', hidden: true, classList: { toggle(name, on) { preview.hidden = on; } } };
        return {
            preview, sources, unitId,
            querySelector: selector => selector === '.expiry-preview' ? preview : { value: '1' },
        };
    });
    const context = vm.createContext({
        products: [product], locations: [{ id: 1, name: 'Toko' }, { id: 2, name: 'Gudang' }],
        document: { querySelectorAll: () => domRows },
        selectedProductUnit: (row, item) => item.product_units.find(unit => unit.id == row.unitId),
        rowStockSources: row => row.sources,
        escapeHtml: value => String(value),
    });
    vm.runInContext(formatter + expiry, context);
    vm.runInContext('renderExpiryPreviews()', context);
    return { domRows, context, product };
}

test('one batch shows only its date; several batches show each date with its quantity, nearest first', () => {
    const { domRows } = fixture([
        { unitId: 1, sources: [{ locationId: '1', quantity: 3 }] },
        { unitId: 2, sources: [{ locationId: '1', quantity: 2 }] },
    ]);
    assert.equal(domRows[0].preview.hidden, false);
    assert.equal(domRows[0].preview.textContent, 'Exp 20/12/2026');
    // Baris kedua melanjutkan sisa batch: 9 Pcs dari 20/12/2026 lalu 15 Pcs dari 01/02/2027.
    assert.equal(domRows[1].preview.textContent, 'Exp 20/12/2026 (9 Pcs), 01/02/2027 (1 Dus 3 Pcs)');
});

test('stock split across locations merges into one line and undated batches come last', () => {
    const { domRows } = fixture([{ unitId: 1, sources: [{ locationId: '1', quantity: 4 }, { locationId: '2', quantity: 3 }] }]);
    assert.equal(domRows[0].preview.textContent, 'Exp 20/12/2026 (4 Pcs), Tanpa tanggal (3 Pcs)');
});

test('products without expiry tracking show nothing and search shows the nearest expiry', () => {
    const { domRows, context, product } = fixture([{ unitId: 1, sources: [{ locationId: '1', quantity: 1 }] }]);
    assert.equal(vm.runInContext('nearestExpiryText(products[0])', context), ' · Exp terdekat 20/12/2026');
    product.is_expirable = false;
    vm.runInContext('renderExpiryPreviews()', context);
    assert.equal(domRows[0].preview.hidden, true);
    assert.equal(vm.runInContext('nearestExpiryText(products[0])', context), '');
});
