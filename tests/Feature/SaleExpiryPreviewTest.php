<?php

namespace Tests\Feature;

use App\Models\{Category, Location, Product, ProductUnit, Sale, Stock, StockBatch, Unit, User};
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// Halaman kasir menerima daftar batch layak jual per lokasi dengan urutan FEFO, sama dengan urutan pengurangan stok.
class SaleExpiryPreviewTest extends TestCase
{
    use RefreshDatabase;

    private Product $product;
    private ProductUnit $pcs;
    private Location $location;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-04 10:00:00', 'Asia/Jakarta'));
        $this->actingAs(User::create(['name' => 'Owner', 'email' => 'expiry-preview@example.com', 'password' => 'password', 'role' => 'owner']));
        $pcs = Unit::create(['name' => 'Pcs']);
        $this->location = Location::create(['name' => 'Toko']);
        $this->product = Product::create(['name' => 'Susu UHT', 'category_id' => Category::create(['name' => 'Minuman'])->id,
            'buy_unit_id' => $pcs->id, 'retail_unit_id' => $pcs->id, 'can_retail' => true, 'conversion_factor' => 1,
            'buy_price' => 5000, 'sell_price_wholesale' => 7000, 'sell_price_retail' => 7000, 'is_active' => true, 'is_expirable' => true]);
        $this->pcs = ProductUnit::create(['product_id' => $this->product->id, 'unit_id' => $pcs->id, 'conversion_to_base' => 1,
            'contains_quantity' => 1, 'buy_price' => 5000, 'sell_price' => 7000, 'is_base_unit' => true,
            'is_default_purchase' => true, 'is_default_sale' => true]);
        Stock::create(['product_id' => $this->product->id, 'location_id' => $this->location->id, 'quantity' => 16]);
        // Sudah lewat (tidak boleh tampil), tanpa tanggal (paling akhir), terjauh, dan terdekat.
        foreach ([['2026-12-01', 4], [null, 2], ['2027-03-01', 6], ['2026-12-20', 4]] as [$expiry, $quantity]) {
            StockBatch::create(['product_id' => $this->product->id, 'location_id' => $this->location->id,
                'received_date' => '2026-11-01', 'expired_date' => $expiry, 'quantity_initial' => $quantity, 'quantity_remaining' => $quantity]);
        }
    }

    private function batches(array $stocks): array
    {
        return collect(collect($stocks)->firstWhere('location_id', $this->location->id)['batches'])
            ->map(fn ($batch) => [$batch['expired_date'], (float) $batch['quantity']])->all();
    }

    public function test_cashier_page_snapshot_and_product_data_list_sellable_batches_nearest_expiry_first(): void
    {
        $expected = [['2026-12-20', 4.0], ['2027-03-01', 6.0], [null, 2.0]];

        $page = $this->get(route('sale.sales.create'))->assertOk()->assertSee('expiry-preview', false);
        $this->assertSame($expected, $this->batches(collect($page->viewData('productsJson'))->firstWhere('id', $this->product->id)['stocks']));
        $this->assertSame($expected, $this->batches($this->getJson(route('sale.stock.data'))->assertOk()->json('products.0.stocks')));
        $this->assertSame($expected, $this->batches($this->getJson(route('sale.product.data', $this->product))->assertOk()->json('stocks')));
    }

    public function test_the_server_takes_the_same_batches_the_cashier_was_shown(): void
    {
        $this->post(route('sale.sales.store'), ['sale_status' => 'pending', 'sale_date' => '2026-12-04', 'transaction_confirmed' => 1,
            'payment_method' => 'tunai', 'amount_paid' => 0, 'items' => [[
                'product_id' => $this->product->id, 'product_unit_id' => $this->pcs->id, 'quantity' => 5, 'unit_price' => 7000,
                'sources' => [['location_id' => $this->location->id, 'quantity' => 5]],
            ]]])->assertRedirect(route('sale.sales.index'));
        $sale = Sale::firstOrFail();
        $used = $sale->items()->first()->sources()->with('stockBatch')->orderBy('id')->get()
            ->map(fn ($source) => [$source->stockBatch->expired_date->toDateString(), (float) $source->base_quantity])->all();
        $this->assertSame([['2026-12-20', 4.0], ['2027-03-01', 1.0]], $used);

        // Saat mengedit transaksi pending, batch yang dipakai transaksi itu dihitung tersedia lagi.
        $edit = $this->get(route('sale.sales.edit', $sale))->assertOk();
        $this->assertSame([['2026-12-20', 4.0], ['2027-03-01', 6.0], [null, 2.0]],
            $this->batches(collect($edit->viewData('productsJson'))->firstWhere('id', $this->product->id)['stocks']));
    }
}
