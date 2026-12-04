<?php

namespace Tests\Feature;

use App\Models\{Category, Location, Product, ProductUnit, Stock, StockBatch, StockTransfer, StockTransferItem, Unit, User};
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// Transfer stok memakai FEFO secara bawaan, tetapi petugas boleh memilih batch kedaluwarsa yang benar-benar dipindahkan.
class TransferBatchSelectionTest extends TestCase
{
    use RefreshDatabase;

    private Product $product;
    private ProductUnit $pcs;
    private Location $gudang;
    private Location $toko;
    private array $batch = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-04 10:00:00', 'Asia/Jakarta'));
        $this->actingAs(User::create(['name' => 'Owner', 'email' => 'transfer-batch@example.com', 'password' => 'password', 'role' => 'owner']));
        $unit = Unit::create(['name' => 'Pcs']);
        $this->gudang = Location::create(['name' => 'Gudang']);
        $this->toko = Location::create(['name' => 'Toko']);
        $this->product = Product::create(['name' => 'Susu UHT', 'category_id' => Category::create(['name' => 'Minuman'])->id,
            'buy_unit_id' => $unit->id, 'buy_price' => 5000, 'sell_price_wholesale' => 7000, 'is_active' => true, 'is_expirable' => true]);
        $this->pcs = ProductUnit::create(['product_id' => $this->product->id, 'unit_id' => $unit->id, 'conversion_to_base' => 1,
            'is_base_unit' => true, 'buy_price' => 5000, 'sell_price' => 7000]);
        Stock::create(['product_id' => $this->product->id, 'location_id' => $this->gudang->id, 'quantity' => 18]);
        // Kedaluwarsa (tidak boleh dipindahkan), terdekat, terjauh, dan tanpa tanggal.
        foreach (['expired' => ['2026-12-01', 2], 'near' => ['2026-12-20', 4], 'far' => ['2027-03-01', 10], 'undated' => [null, 2]] as $key => [$expiry, $quantity]) {
            $this->batch[$key] = StockBatch::create(['product_id' => $this->product->id, 'location_id' => $this->gudang->id,
                'received_date' => '2026-11-01', 'expired_date' => $expiry, 'quantity_initial' => $quantity, 'quantity_remaining' => $quantity]);
        }
    }

    private function transfer(int $quantity, ?array $batches = null)
    {
        $item = ['product_id' => $this->product->id, 'product_unit_id' => $this->pcs->id, 'quantity' => $quantity];
        if ($batches !== null) {
            $item['batches'] = collect($batches)->map(fn ($amount, $key) => ['stock_batch_id' => $this->batch[$key]->id, 'quantity' => $amount])->values()->all();
        }

        return $this->post(route('inventory.transfers.store'), ['from_location_id' => $this->gudang->id, 'to_location_id' => $this->toko->id,
            'transfer_date' => '2026-12-04', 'items' => [$item]]);
    }

    private function remaining(string $key): float
    {
        return (float) $this->batch[$key]->fresh()->quantity_remaining;
    }

    public function test_form_and_availability_list_sellable_batches_in_fefo_order(): void
    {
        $expected = [['2026-12-20', 4.0], ['2027-03-01', 10.0], [null, 2.0]];
        $form = $this->get(route('inventory.transfers.create'))->assertOk()->assertSee('transfer-expiry-preview', false);
        $stocks = collect($form->viewData('productsJson'))->firstWhere('id', $this->product->id)['stocks'];
        $this->assertSame($expected, collect($stocks[0]['batches'])->map(fn ($b) => [$b['expired_date'], (float) $b['quantity']])->all());

        $availability = $this->getJson(route('inventory.transfers.availability', ['from_location_id' => $this->gudang->id, 'product_ids' => [$this->product->id]]))->assertOk();
        $this->assertSame($expected, collect($availability->json('products.0.batches'))->map(fn ($b) => [$b['expired_date'], (float) $b['quantity']])->all());
    }

    public function test_without_a_choice_the_transfer_uses_fefo(): void
    {
        $this->transfer(5)->assertSessionHasNoErrors();
        $this->assertSame(0.0, $this->remaining('near'));
        $this->assertSame(9.0, $this->remaining('far'));
        $item = StockTransferItem::firstOrFail();
        $this->assertSame('fefo', $item->batch_selection);
        $this->assertSame(['2026-12-20', '2027-03-01'], array_column($item->expiry_details, 'expired_date'));
        $this->get(route('inventory.transfers.show', StockTransfer::firstOrFail()))->assertOk()->assertSee('FEFO');
    }

    public function test_staff_can_move_the_batch_they_physically_took(): void
    {
        $this->transfer(6, ['near' => 0, 'far' => 6])->assertSessionHasNoErrors();

        $this->assertSame(4.0, $this->remaining('near'));
        $this->assertSame(4.0, $this->remaining('far'));
        $this->assertEquals(12, Stock::where(['product_id' => $this->product->id, 'location_id' => $this->gudang->id])->value('quantity'));
        $moved = StockBatch::where('location_id', $this->toko->id)->get();
        $this->assertSame(['2027-03-01'], $moved->map(fn ($batch) => $batch->expired_date->toDateString())->all());
        $this->assertEquals(6, $moved->first()->quantity_remaining);

        $item = StockTransferItem::firstOrFail();
        $this->assertSame('manual', $item->batch_selection);
        $this->assertSame([['2027-03-01', '6.0000']], array_map(fn ($d) => [$d['expired_date'], $d['quantity']], $item->expiry_details));
        $this->get(route('inventory.transfers.show', StockTransfer::firstOrFail()))->assertOk()->assertSee('Dipilih manual');
    }

    public function test_fefo_order_is_the_same_for_preview_transfer_and_sale_including_ties(): void
    {
        // Dua batch dengan kedaluwarsa sama: yang diterima lebih dulu harus keluar lebih dulu.
        $older = StockBatch::create(['product_id' => $this->product->id, 'location_id' => $this->gudang->id,
            'received_date' => '2026-10-01', 'expired_date' => '2026-12-20', 'quantity_initial' => 3, 'quantity_remaining' => 3]);
        Stock::where(['product_id' => $this->product->id, 'location_id' => $this->gudang->id])->update(['quantity' => 21]);

        $preview = collect($this->product->fresh()->load('stockBatches')->sellableBatchPreview($this->gudang->id))->pluck('id')->all();
        $this->assertSame([$older->id, $this->batch['near']->id, $this->batch['far']->id, $this->batch['undated']->id], $preview);

        // Transfer tanpa pilihan mengikuti urutan pratinjau yang sama.
        $this->transfer(5)->assertSessionHasNoErrors();
        $this->assertSame([$older->id, $this->batch['near']->id], array_column(StockTransferItem::firstOrFail()->expiry_details, 'stock_batch_id'));
        $this->assertSame(0.0, (float) $older->fresh()->quantity_remaining);
        $this->assertSame(2.0, $this->remaining('near'));

        // Penjualan dari lokasi tujuan tetap FEFO: batch hasil transfer dengan kedaluwarsa terdekat dipakai dulu.
        $sold = app(\App\Services\StockService::class)->deductStock($this->product, $this->toko, 4, (string) $this->pcs->id);
        $this->assertSame(['2026-12-20'], collect($sold)->pluck('stock_batch_id')->map(fn ($id) => StockBatch::find($id)->expired_date->toDateString())->unique()->values()->all());
    }

    public function test_empty_or_zero_batch_choices_fall_back_to_fefo(): void
    {
        $this->transfer(5, ['near' => 0, 'far' => 0])->assertSessionHasNoErrors();
        $item = StockTransferItem::firstOrFail();
        $this->assertSame('fefo', $item->batch_selection);
        $this->assertSame(0.0, $this->remaining('near'));
        $this->assertSame(9.0, $this->remaining('far'));
    }

    public function test_batch_quantities_follow_the_transfer_unit(): void
    {
        $pack = ProductUnit::create(['product_id' => $this->product->id, 'unit_id' => Unit::create(['name' => 'Pack'])->id,
            'conversion_to_base' => 2, 'is_base_unit' => false, 'buy_price' => 10000, 'sell_price' => 14000]);

        // 3 Pack dari batch terjauh = 6 Pcs.
        $this->post(route('inventory.transfers.store'), ['from_location_id' => $this->gudang->id, 'to_location_id' => $this->toko->id,
            'transfer_date' => '2026-12-04', 'items' => [['product_id' => $this->product->id, 'product_unit_id' => $pack->id, 'quantity' => 3,
                'batches' => [['stock_batch_id' => $this->batch['near']->id, 'quantity' => 0], ['stock_batch_id' => $this->batch['far']->id, 'quantity' => 3]]]]])
            ->assertSessionHasNoErrors();

        $this->assertSame(4.0, $this->remaining('near'));
        $this->assertSame(4.0, $this->remaining('far'));
        $this->assertSame([['2027-03-01', '6.0000']], array_map(fn ($d) => [$d['expired_date'], $d['quantity']], StockTransferItem::firstOrFail()->expiry_details));
    }

    public function test_invalid_batch_choices_are_rejected_without_moving_stock(): void
    {
        // Total tidak sama dengan jumlah transfer.
        $this->transfer(6, ['far' => 5])->assertSessionHasErrors('items.0.quantity');
        // Melebihi isi batch.
        $this->transfer(6, ['near' => 6])->assertSessionHasErrors('items.0.quantity');
        // Batch kedaluwarsa tidak boleh dipindahkan.
        $this->transfer(2, ['expired' => 2])->assertSessionHasErrors('items.0.quantity');

        $otherBatch = StockBatch::create(['product_id' => $this->product->id, 'location_id' => $this->toko->id,
            'received_date' => '2026-11-01', 'expired_date' => '2027-01-01', 'quantity_initial' => 5, 'quantity_remaining' => 5]);
        // Batch dari lokasi lain tidak bisa dipakai sebagai asal.
        $this->post(route('inventory.transfers.store'), ['from_location_id' => $this->gudang->id, 'to_location_id' => $this->toko->id,
            'transfer_date' => '2026-12-04', 'items' => [['product_id' => $this->product->id, 'product_unit_id' => $this->pcs->id, 'quantity' => 2,
                'batches' => [['stock_batch_id' => $otherBatch->id, 'quantity' => 2]]]]])->assertSessionHasErrors('items.0.quantity');

        $this->assertDatabaseCount('stock_transfers', 0);
        $this->assertSame(4.0, $this->remaining('near'));
        $this->assertSame(10.0, $this->remaining('far'));
    }
}
