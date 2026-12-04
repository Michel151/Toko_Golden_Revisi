import { readFileSync } from 'node:fs';
import vm from 'node:vm';
import assert from 'node:assert/strict';
import test from 'node:test';

const view = readFileSync(new URL('../../resources/views/inventory/transfers/scripts.blade.php', import.meta.url), 'utf8');
const helpers = view.slice(view.indexOf('function formatStok('), view.indexOf('// Mengambil jumlah stok yang ditampilkan pada pilihan barang.'));

// Form transfer menampilkan batch FEFO dan memeriksa pilihan batch manual (dalam satuan transfer) sebelum disimpan.
function fixture(item) {
    const product = {
        id: 1, is_expirable: true,
        product_units: [{ id: 2, name: 'Dus', conversion_to_base: 12 }, { id: 1, name: 'Pcs', conversion_to_base: 1 }],
        stocks: [{ location_id: 1, sellable_quantity: 54, batches: [
            { id: 7, expired_date: '2026-12-20', quantity: 4 },
            { id: 8, expired_date: '2027-03-01', quantity: 24 },
            { id: 9, expired_date: '2027-06-01', quantity: 26 },
        ] }],
    };
    const context = vm.createContext({
        products: [product], acceptedSource: '1',
        fromLocation: { selectedOptions: [{ textContent: 'Gudang' }] },
        numberFormat: new Intl.NumberFormat('id-ID', { maximumFractionDigits: 4 }),
        escapeHtml: value => String(value),
        item,
    });
    vm.runInContext(helpers, context);
    const run = code => vm.runInContext(code, context);
    const picked = () => JSON.parse(run('JSON.stringify(products[0].stocks[0].batches.map(batch => selectedBatchQuantity(item, batch.id)))'));
    return { run, item, picked };
}

test('without a choice the preview follows FEFO across batches', () => {
    const { run } = fixture({ product_id: 1, product_unit_id: 1, quantity: '6' });
    assert.equal(run('expiryPreviewText(item, products[0])'), 'Exp 20/12/2026 (4 Pcs), 01/03/2027 (2 Pcs)');
    assert.equal(run('batchProblem(item, products[0])'), '');
    const one = fixture({ product_id: 1, product_unit_id: 1, quantity: '3' });
    assert.equal(one.run('expiryPreviewText(item, products[0])'), 'Exp 20/12/2026');
});

test('opening the picker fills whole transfer units in FEFO order and skips batches smaller than one unit', () => {
    const { run, item, picked } = fixture({ product_id: 1, product_unit_id: 2, quantity: '2' });
    item.batches = run('fefoBatchSelection(item, products[0])');
    // Batch 4 Pcs tidak cukup untuk 1 Dus, jadi Dus diambil dari batch berikutnya.
    assert.deepEqual(picked(), [0, 2, 0]);
    assert.equal(run('batchProblem(item, products[0])'), '');
    assert.equal(run('expiryPreviewText(item, products[0])'), 'Exp 01/03/2027');
    // Sisa kecil di batch terdekat tetap diingatkan agar tidak tertinggal.
    assert.equal(run('skippedNearerBatch(item, products[0])'), 'Masih ada 4 Pcs Exp 20/12/2026 di Gudang yang lebih dekat kedaluwarsa. Pakai satuan Pcs untuk ikut memindahkannya.');
    // Jika sisa kecil itu ikut dipindahkan dengan satuan Pcs, peringatan hilang.
    item.product_unit_id = 1;
    item.batches = [{ stock_batch_id: 7, quantity: 4 }, { stock_batch_id: 8, quantity: 20 }, { stock_batch_id: 9, quantity: 0 }];
    assert.equal(run('skippedNearerBatch(item, products[0])'), '');
    assert.equal(run('expiryPreviewText(item, products[0])'), 'Exp 20/12/2026 (4 Pcs), 01/03/2027 (1 Dus 8 Pcs)');
});

test('changing the transfer quantity updates the chosen batches automatically', () => {
    const { run, item, picked } = fixture({ product_id: 1, product_unit_id: 2, quantity: '1',
        batches: [{ stock_batch_id: 7, quantity: 0 }, { stock_batch_id: 8, quantity: 0 }, { stock_batch_id: 9, quantity: 1 }] });
    // Satu batch dipilih: jumlahnya mengikuti jumlah transfer selama stok batch cukup.
    item.quantity = '2';
    run('rebalanceBatchSelection(item, products[0])');
    assert.deepEqual(picked(), [0, 0, 2]);
    // Batch pilihan penuh, sisanya diambil dari batch FEFO berikutnya.
    item.quantity = '3';
    run('rebalanceBatchSelection(item, products[0])');
    assert.deepEqual(picked(), [0, 1, 2]);
    assert.equal(run('batchProblem(item, products[0])'), '');
    // Pengurangan diambil dari batch dengan kedaluwarsa paling jauh lebih dulu.
    item.quantity = '1';
    run('rebalanceBatchSelection(item, products[0])');
    assert.deepEqual(picked(), [0, 1, 0]);
});

test('manual choices warn about skipped nearer batches and must match the transfer quantity', () => {
    const { run, item } = fixture({ product_id: 1, product_unit_id: 1, quantity: '12',
        batches: [{ stock_batch_id: 7, quantity: 0 }, { stock_batch_id: 8, quantity: '12' }, { stock_batch_id: 9, quantity: 0 }] });
    assert.equal(run('skippedNearerBatch(item, products[0])'), 'Masih ada batch Exp 20/12/2026 di Gudang yang lebih dekat kedaluwarsa dan belum dipindahkan.');
    assert.equal(run('batchProblem(item, products[0])'), '');

    item.batches[1].quantity = '10';
    // Jumlah dalam satuan kecil disertai konversinya agar mudah dihitung.
    assert.equal(run('batchProblem(item, products[0])'), 'Total batch dipilih 10 Pcs, harus 12 Pcs (1 Dus).');
    assert.equal(run('unitQuantityText(50, products[0].product_units[1], products[0])'), '50 Pcs (4 Dus 2 Pcs)');
    assert.equal(run('unitQuantityText(2, products[0].product_units[0], products[0])'), '2 Dus');
    // Status total: satu angka jika pas, selisih jika kurang atau lebih.
    const status = () => JSON.parse(run('JSON.stringify(batchTotalStatus(item, products[0]))'));
    assert.deepEqual(status(), { text: 'Dipilih 10 Pcs, kurang 2 Pcs', matched: false });
    item.batches[1].quantity = '12';
    assert.deepEqual(status(), { text: '✓ 12 Pcs (1 Dus)', matched: true });
    item.batches[1].quantity = '14';
    assert.deepEqual(status(), { text: 'Dipilih 14 Pcs (1 Dus 2 Pcs), lebih 2 Pcs', matched: false });
    item.batches[1].quantity = '10';
    item.batches[0].quantity = '5';
    assert.equal(run('batchProblem(item, products[0])'), 'Batch Exp 20/12/2026 hanya tersedia 4 Pcs.');

    const dus = fixture({ product_id: 1, product_unit_id: 2, quantity: '3',
        batches: [{ stock_batch_id: 7, quantity: 0 }, { stock_batch_id: 8, quantity: 3 }] });
    assert.equal(dus.run('batchProblem(item, products[0])'), 'Batch Exp 01/03/2027 hanya cukup untuk 2 Dus. Pakai satuan Pcs untuk mengambil sisanya.');
    dus.item.batches = [{ stock_batch_id: 99, quantity: 1 }];
    assert.match(dus.run('batchProblem(item, products[0])'), /sudah tidak tersedia/);
});
