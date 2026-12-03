<?php

namespace Tests\Feature;

use App\Models\{Category, InventoryCostBalance, Location, Product, PurchaseOrder, Sale, StockOpname, Supplier, Unit, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// Memastikan HPP moving average tetap benar setelah revisi: harga beli tidak diisi di form barang,
// stok awal masuk lewat stock opname, gudang aktif diatur dari isian stok minimum, dan harga supplier
// diperbarui dari penerimaan barang.
class HppRevisionFlowTest extends TestCase
{
    use RefreshDatabase;

    private Location $location;
    private Supplier $supplier;
    private Product $product;
    private int $dusId;
    private int $pcsId;

    protected function setUp(): void
    {
        parent::setUp();
        // Sama dengan pengaturan database toko saat ini: HPP otomatis dimulai dari stok nol.
        DB::table('inventory_cost_settings')->where('id', 1)->update(['automatic_from_zero' => true]);
        $this->travelTo(now('Asia/Jakarta')->setDate(2026, 10, 21)->setTime(10, 0));
        $this->actingAs(User::create(['name' => 'Owner', 'email' => 'hpp-revision@test.com', 'password' => 'password', 'role' => 'owner']));
        $this->location = Location::create(['name' => 'Toko']);
        $this->supplier = Supplier::create(['name' => 'Supplier Utama']);
        $dus = Unit::create(['name' => 'Dus']);
        $pcs = Unit::create(['name' => 'Pcs']);

        // Tambah barang manual. Harga beli yang ikut terkirim harus diabaikan.
        $this->post(route('master.products.store'), [
            'name' => 'Biskuit', 'category_id' => Category::create(['name' => 'Snack'])->id, 'is_active' => 1,
            'base_unit_index' => 1, 'default_purchase_unit_index' => 0, 'default_sale_unit_index' => 1,
            'supplier_ids' => [$this->supplier->id],
            'locations' => [$this->location->id => '0'], 'location_units' => [$this->location->id => 1],
            'product_units' => [
                ['unit_id' => $dus->id, 'contains_quantity' => 12, 'contains_unit_index' => 1, 'buy_price' => 999999, 'sell_price' => 30000],
                ['unit_id' => $pcs->id, 'contains_quantity' => 1, 'contains_unit_index' => '', 'buy_price' => 999999, 'sell_price' => 3000],
            ],
        ])->assertSessionHasNoErrors();
        $this->product = Product::firstOrFail();
        $this->dusId = $this->product->productUnits()->where('unit_id', $dus->id)->value('id');
        $this->pcsId = $this->product->productUnits()->where('unit_id', $pcs->id)->value('id');
    }

    private function balance(float $quantity, float $value, float $average): void
    {
        $state = InventoryCostBalance::findOrFail($this->product->id);
        $this->assertEquals($quantity, (float) $state->quantity, 'Jumlah saldo HPP');
        $this->assertEquals($value, (float) $state->inventory_value, 'Nilai persediaan');
        $this->assertEqualsWithDelta($average, (float) $state->average_cost, .000001, 'HPP rata-rata per Pcs');
    }

    private function sell(float $quantity): Sale
    {
        $this->post(route('sale.sales.store'), ['sale_status' => 'paid', 'sale_date' => '2026-10-21',
            'transaction_confirmed' => 1, 'payment_method' => 'tunai', 'amount_paid' => 10000000,
            'items' => [['product_id' => $this->product->id, 'product_unit_id' => $this->pcsId,
                'quantity' => $quantity, 'unit_price' => '3000', 'sources' => [['location_id' => $this->location->id, 'quantity' => $quantity]]]],
        ])->assertSessionHasNoErrors()->assertSessionMissing('error');

        return Sale::latest('id')->firstOrFail();
    }

    public function test_hpp_follows_opname_value_and_purchase_invoices_not_the_product_form(): void
    {
        $this->assertEquals(0, $this->product->buy_price);

        // 1. Stok awal lewat stock opname: 24 Pcs dengan nilai perolehan Rp1.000 per Pcs.
        $this->post(route('inventory.opnames.store'), ['location_id' => $this->location->id, 'opname_date' => '2026-10-21'])->assertSessionHasNoErrors();
        $opname = StockOpname::firstOrFail();
        $item = $opname->items()->where('product_id', $this->product->id)->firstOrFail();
        $this->post(route('inventory.opnames.complete', $opname), ['items' => [$item->id => [
            'physical_quantity' => 24, 'valuation_unit_cost' => '1000', 'notes' => 'Stok awal barang baru.',
        ]]])->assertSessionHasNoErrors();
        $this->balance(24, 24000, 1000);

        // 2. Ubah barang lewat form dengan harga beli palsu: HPP dan harga beli tidak boleh berubah.
        $entries = DB::table('inventory_cost_entries')->count();
        $this->put(route('master.products.update', $this->product), [
            'name' => 'Biskuit', 'category_id' => $this->product->category_id, 'is_active' => 1,
            'base_unit_index' => 1, 'default_purchase_unit_index' => 0, 'default_sale_unit_index' => 1,
            'locations' => [$this->location->id => '6'], 'location_units' => [$this->location->id => 1],
            'product_units' => [
                ['unit_id' => Unit::where('name', 'Dus')->value('id'), 'contains_quantity' => 12, 'contains_unit_index' => 1, 'buy_price' => 1, 'sell_price' => 32000],
                ['unit_id' => Unit::where('name', 'Pcs')->value('id'), 'contains_quantity' => 1, 'contains_unit_index' => '', 'buy_price' => 1, 'sell_price' => 3000],
            ],
        ])->assertSessionHasNoErrors();
        $this->balance(24, 24000, 1000);
        $this->assertSame($entries, DB::table('inventory_cost_entries')->count());
        $this->assertEquals(0, $this->product->fresh()->buy_price);

        // 3. Jual 6 Pcs: HPP = 6 x Rp1.000.
        $first = $this->sell(6)->items()->firstOrFail();
        $this->assertSame('moving_average', $first->cost_method);
        $this->assertEquals(6000, $first->cost_subtotal);
        $this->balance(18, 18000, 1000);

        // 4. Terima 1 Dus (12 Pcs) seharga Rp18.000 dari supplier: rata-rata menjadi (18.000 + 18.000) / 30.
        $order = PurchaseOrder::create(['po_number' => 'PO-HPP-1', 'supplier_id' => $this->supplier->id, 'order_date' => '2026-10-21',
            'status' => 'pending', 'created_by' => auth()->id()]);
        $orderItem = $order->items()->create(['product_id' => $this->product->id, 'product_unit_id' => $this->dusId, 'quantity_ordered' => 1, 'buy_price' => 18000]);
        $this->post(route('purchase.receipts.store'), ['purchase_order_id' => $order->id, 'receipt_date' => '2026-10-21',
            'items' => [['purchase_order_item_id' => $orderItem->id, 'product_id' => $this->product->id, 'product_unit_id' => $this->dusId,
                'quantity_received' => 1, 'allocations' => [['location_id' => $this->location->id, 'quantity' => 1]]]],
        ])->assertSessionHasNoErrors();
        $this->balance(30, 36000, 1200);

        // Harga beli terakhir dan harga supplier mengikuti faktur, tanpa mengubah HPP.
        $this->assertEquals(18000, $this->product->fresh()->buy_price);
        $this->assertEquals(18000, $this->product->suppliers()->first()->pivot->buy_price);
        $this->assertEquals(1500, $this->product->fresh()->load('productUnits')->lastBuyBaseCost());

        // 5. Jual 10 Pcs: HPP memakai rata-rata Rp1.200, bukan harga beli terakhir Rp1.500.
        $second = $this->sell(10)->items()->firstOrFail();
        $this->assertEquals(12000, $second->cost_subtotal);
        $this->balance(20, 24000, 1200);

        // 6. Laporan laba rugi memakai HPP yang tercatat: 6.000 + 12.000.
        $this->assertEquals(18000, (float) DB::table('sale_items')->sum('cost_subtotal'));
        $this->get(route('report.profit-loss', ['from' => '2026-10-21', 'to' => '2026-10-21']))->assertOk()
            ->assertViewHas('cost', fn ($cost) => (float) $cost === 18000.0)
            ->assertViewHas('incompleteCount', 0);
    }
}
