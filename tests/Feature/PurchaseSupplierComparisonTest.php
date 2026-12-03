<?php

namespace Tests\Feature;

use App\Models\{Category, Location, Product, PurchaseOrder, Supplier, Unit, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// Owner bisa mencari barang dulu di form PO lalu membandingkan harga semua supplier barang tersebut.
class PurchaseSupplierComparisonTest extends TestCase
{
    use RefreshDatabase;

    private Location $location;
    private Supplier $sumber;
    private Supplier $makmur;
    private Supplier $baru;
    private Product $product;
    private Product $orphan;
    private int $dusId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now('Asia/Jakarta')->setDate(2026, 10, 21)->setTime(10, 0));
        $this->actingAs(User::create(['name' => 'Owner', 'email' => 'compare@test.com', 'password' => 'password', 'role' => 'owner']));
        $this->location = Location::create(['name' => 'Toko']);
        $this->sumber = Supplier::create(['name' => 'CV Sumber Rejeki']);
        $this->makmur = Supplier::create(['name' => 'Toko Makmur']);
        $this->baru = Supplier::create(['name' => 'PT Baru']);
        $dus = Unit::create(['name' => 'Dus']);
        $pcs = Unit::create(['name' => 'Pcs']);
        $category = Category::create(['name' => 'Sembako']);

        foreach (['Minyak Goreng' => [$this->sumber->id, $this->makmur->id, $this->baru->id], 'Gula Pasir' => []] as $name => $supplierIds) {
            $this->post(route('master.products.store'), [
                'name' => $name, 'category_id' => $category->id, 'is_active' => 1,
                'base_unit_index' => 1, 'default_purchase_unit_index' => 0, 'default_sale_unit_index' => 1,
                'supplier_ids' => $supplierIds,
                'locations' => [$this->location->id => '0'], 'location_units' => [$this->location->id => 1],
                'product_units' => [
                    ['unit_id' => $dus->id, 'contains_quantity' => 12, 'contains_unit_index' => 1, 'sell_price' => 80000],
                    ['unit_id' => $pcs->id, 'contains_quantity' => 1, 'contains_unit_index' => '', 'sell_price' => 7000],
                ],
            ])->assertSessionHasNoErrors();
        }
        $this->product = Product::where('name', 'Minyak Goreng')->firstOrFail();
        $this->orphan = Product::where('name', 'Gula Pasir')->firstOrFail();
        $this->dusId = $this->product->productUnits()->where('unit_id', $dus->id)->value('id');

        // CV Sumber Rejeki: harga dari penerimaan barang Rp65.000/Dus. Toko Makmur: diisi manual Rp63.000/Dus. PT Baru: belum ada harga.
        $order = PurchaseOrder::create(['po_number' => 'PO-CMP-1', 'supplier_id' => $this->sumber->id, 'order_date' => '2026-10-20',
            'status' => 'pending', 'created_by' => auth()->id()]);
        $item = $order->items()->create(['product_id' => $this->product->id, 'product_unit_id' => $this->dusId, 'quantity_ordered' => 1, 'buy_price' => 65000]);
        $this->post(route('purchase.receipts.store'), ['purchase_order_id' => $order->id, 'receipt_date' => '2026-10-20',
            'items' => [['purchase_order_item_id' => $item->id, 'product_id' => $this->product->id, 'product_unit_id' => $this->dusId,
                'quantity_received' => 1, 'allocations' => [['location_id' => $this->location->id, 'quantity' => 1]]]],
        ])->assertSessionHasNoErrors();
        $this->product->suppliers()->updateExistingPivot($this->makmur->id, ['buy_price' => 63000]);
    }

    public function test_po_form_lists_every_supplier_of_a_product_cheapest_first(): void
    {
        $page = $this->get(route('purchase.orders.create'))->assertOk()
            ->assertSee('Cari Barang untuk Bandingkan Harga Supplier')
            ->assertSee('id="compareProductSelect"', false);

        $comparison = $page->viewData('productComparisonsJson')[$this->product->id];
        $this->assertSame('Dus', $comparison['unit']);
        $this->assertSame(['Toko Makmur', 'CV Sumber Rejeki', 'PT Baru'], array_column($comparison['suppliers'], 'name'));
        $this->assertSame([63000.0, 65000.0, 0.0], array_column($comparison['suppliers'], 'price'));
        $this->assertSame([true, false, false], array_column($comparison['suppliers'], 'is_cheapest'));
        // Tanggal hanya ada untuk supplier yang pernah mengirim; selain itu berarti diisi manual.
        $this->assertSame([null, '2026-10-20', null], array_column($comparison['suppliers'], 'last_receipt_date'));
        $this->assertSame('1 Dus', $comparison['stock']);

        // Barang tanpa supplier tetap bisa dicari, dengan daftar supplier kosong.
        $this->assertSame([], $page->viewData('productComparisonsJson')[$this->orphan->id]['suppliers']);
    }

    public function test_draft_po_edit_form_also_has_the_comparison_panel(): void
    {
        $order = PurchaseOrder::create(['po_number' => 'PO-CMP-2', 'supplier_id' => $this->sumber->id, 'order_date' => '2026-10-21',
            'status' => 'draft', 'created_by' => auth()->id()]);
        $order->items()->create(['product_id' => $this->product->id, 'product_unit_id' => $this->dusId, 'quantity_ordered' => 2, 'buy_price' => 65000]);

        $this->get(route('purchase.orders.edit', $order))->assertOk()
            ->assertSee('Cari Barang untuk Bandingkan Harga Supplier')
            ->assertViewHas('productComparisonsJson', fn ($data) => count($data[$this->product->id]['suppliers']) === 3)
            ->assertSee('po-price-hint', false);
    }

    public function test_supplier_product_units_include_conversion_for_price_hints(): void
    {
        $units = collect($this->getJson(route('purchase.orders.supplier-products', $this->makmur))->assertOk()->json('0.units'));

        $this->assertEquals(12, $units->firstWhere('name', 'Dus')['conversion']);
        $this->assertEquals(1, $units->firstWhere('name', 'Pcs')['conversion']);
        $this->assertEquals(5250, $units->firstWhere('name', 'Pcs')['buy_price']);
    }

    public function test_product_detail_shows_supplier_price_list(): void
    {
        $text = preg_replace('/\s+/', ' ', strip_tags($this->get(route('master.products.show', $this->product))->assertOk()->getContent()));

        $this->assertStringContainsString('Daftar Harga Supplier', $text);
        $this->assertMatchesRegularExpression('/Toko Makmur Rp 63\.000 Termurah Diisi manual/', $text);
        $this->assertMatchesRegularExpression('/CV Sumber Rejeki Rp 65\.000 Penerimaan 20\/10\/2026/', $text);
        $this->assertMatchesRegularExpression('/PT Baru Belum ada harga/', $text);

        $this->get(route('master.products.show', $this->orphan))->assertOk()
            ->assertSee('Belum ada supplier untuk barang ini. Hubungkan di menu Barang atau Supplier.');
    }
}
