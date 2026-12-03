import { readFileSync } from 'node:fs';
import vm from 'node:vm';
import assert from 'node:assert/strict';
import test from 'node:test';

const view = readFileSync(new URL('../../resources/views/master/products/form.blade.php', import.meta.url), 'utf8');
const code = view.slice(view.indexOf('function updateUnitPreview()'), view.indexOf('function addProductUnitRow()'));

// Harga beli hanya ditampilkan dari data tersimpan (per satuan dasar), bukan diketik di form.
function form(baseUnitCost = '35200') {
    const classes = () => {
        const set = new Set();
        return { set, add: (...names) => names.forEach(name => set.add(name)), remove: (...names) => names.forEach(name => set.delete(name)),
            toggle: (name, on) => on ? set.add(name) : set.delete(name) };
    };
    const elements = {
        baseUnitIndex: { value: '3' },
        purchaseUnitIndex: { value: '0' },
        unitPreview: { textContent: '' },
        productUnitsTable: { dataset: { baseUnitCost } },
    };
    const rows = ['Dus', 'Bal', 'Slop', 'Bungkus'].map((name, index) => {
        const fields = {
            '.unit-select': { options: [{ text: name }], selectedIndex: 0 },
            '.contains-qty-input': { value: String([6, 10, 10, 16][index]) },
            '.contains-unit-select': { value: index === 3 ? '' : String(index + 1) },
            '.conversion-input': { value: '' },
            '.conversion-preview': { value: '' },
            '.buy-price-display': { value: '' },
            '.sell-price-input': { value: ['22.000.000', '3.600.000', '360.000', '36.000'][index] },
            '.margin-percent': { textContent: '', classList: classes() },
            '.margin-amount': { textContent: '', classList: classes() },
        };
        return { querySelector: selector => fields[selector] };
    });
    const context = vm.createContext({
        Intl,
        document: { querySelectorAll: () => rows, getElementById: id => elements[id] },
    });
    vm.runInContext(code, context);
    const field = (selector, key = 'value') => rows.map(row => row.querySelector(selector)[key]);
    return {
        rows, elements,
        refresh: () => vm.runInContext('updateUnitPreview()', context),
        prices: () => field('.buy-price-display'),
        margins: () => field('.margin-percent', 'textContent'),
        amounts: () => field('.margin-amount', 'textContent'),
    };
}

test('stored buy price is shown for every unit and does not follow the purchase radio', () => {
    const ui = form();
    ui.refresh();
    assert.deepEqual(ui.prices(), ['21.120.000', '3.520.000', '352.000', '35.200']);
    ui.elements.purchaseUnitIndex.value = '1';
    ui.refresh();
    assert.deepEqual(ui.prices(), ['21.120.000', '3.520.000', '352.000', '35.200']);
});

test('margin compares sell price with buy price and marks losses in red', () => {
    const ui = form();
    ui.refresh();
    assert.deepEqual(ui.margins(), ['4,2%', '2,3%', '2,3%', '2,3%']);
    assert.deepEqual(ui.amounts(), ['Rp880.000', 'Rp80.000', 'Rp8.000', 'Rp800']);
    ui.rows[3].querySelector('.sell-price-input').value = '30.000';
    ui.refresh();
    assert.equal(ui.margins()[3], '-14,8%');
    assert.equal(ui.amounts()[3], '−Rp5.200');
    assert.ok(ui.rows[3].querySelector('.margin-percent').classList.set.has('text-danger'));
});

test('changing packaging recalculates the displayed buy price', () => {
    const ui = form();
    ui.rows[0].querySelector('.contains-qty-input').value = '8';
    ui.refresh();
    assert.deepEqual(ui.prices(), ['28.160.000', '3.520.000', '352.000', '35.200']);
    assert.equal(ui.rows[3].querySelector('.conversion-input').value, 1);
});

test('products without purchase history show a dash instead of a price or margin', () => {
    const ui = form('0');
    ui.refresh();
    assert.deepEqual(ui.prices(), ['—', '—', '—', '—']);
    assert.deepEqual(ui.margins(), ['—', '—', '—', '—']);
    assert.deepEqual(ui.amounts(), Array(4).fill('Belum ada harga beli'));
});

test('invalid and cyclic chains clear derived prices', () => {
    const ui = form();
    ui.rows[1].querySelector('.contains-unit-select').value = '0';
    ui.refresh();
    // Dus dan Bal saling berisi (berputar), sedangkan Slop tetap valid karena berisi Bungkus.
    assert.deepEqual(ui.prices(), ['—', '—', '352.000', '35.200']);
});
