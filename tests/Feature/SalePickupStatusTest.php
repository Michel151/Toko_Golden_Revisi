<?php

namespace Tests\Feature;

use App\Models\{Category, Location, Product, ProductUnit, Sale, Stock, Unit, User};
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// Status pengambilan mencatat apakah barang yang dijual sudah diserahkan ke pembeli, terpisah dari status pembayaran.
class SalePickupStatusTest extends TestCase
{
    use RefreshDatabase;

    private User $kasir;
    private Product $product;
    private ProductUnit $pcs;
    private Location $location;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-04 10:00:00', 'Asia/Jakarta'));
        $this->kasir = User::create(['name' => 'Kasir', 'email' => 'pickup-kasir@example.com', 'password' => 'password', 'role' => 'kasir']);
        $this->actingAs($this->kasir);
        $unit = Unit::create(['name' => 'Pcs']);
        $this->location = Location::create(['name' => 'Toko']);
        $this->product = Product::create(['name' => 'Beras 5kg', 'category_id' => Category::create(['name' => 'Sembako'])->id,
            'buy_unit_id' => $unit->id, 'retail_unit_id' => $unit->id, 'can_retail' => true, 'conversion_factor' => 1,
            'buy_price' => 60000, 'sell_price_wholesale' => 70000, 'sell_price_retail' => 70000, 'is_active' => true, 'is_expirable' => false]);
        $this->pcs = ProductUnit::create(['product_id' => $this->product->id, 'unit_id' => $unit->id, 'conversion_to_base' => 1,
            'contains_quantity' => 1, 'buy_price' => 60000, 'sell_price' => 70000, 'is_base_unit' => true,
            'is_default_purchase' => true, 'is_default_sale' => true]);
        Stock::create(['product_id' => $this->product->id, 'location_id' => $this->location->id, 'quantity' => 20]);
    }

    private function sell(array $extra = [])
    {
        return $this->post(route('sale.sales.store'), $extra + ['sale_status' => 'paid', 'sale_date' => '2026-12-04', 'transaction_confirmed' => 1,
            'payment_method' => 'tunai', 'amount_paid' => '140000', 'items' => [[
                'product_id' => $this->product->id, 'product_unit_id' => $this->pcs->id, 'quantity' => 2, 'unit_price' => 70000,
                'sources' => [['location_id' => $this->location->id, 'quantity' => 2]],
            ]]]);
    }

    private function stock(): float
    {
        return (float) Stock::where('product_id', $this->product->id)->value('quantity');
    }

    public function test_paid_sale_is_picked_up_immediately_by_default(): void
    {
        $this->sell()->assertRedirect(route('sale.sales.index'));
        $sale = Sale::firstOrFail();

        $this->assertSame('picked_up', $sale->pickupStatus());
        $this->assertSame('2026-12-04 10:00:00', $sale->picked_up_at->format('Y-m-d H:i:s'));
        $this->assertSame($this->kasir->id, (int) $sale->picked_up_by);
        $this->get(route('sale.sales.show', $sale))->assertOk()->assertSee('Sudah Diambil')->assertDontSee('Tandai Sudah Diambil');
        $this->get(route('sale.sales.print', $sale))->assertOk();
    }

    public function test_goods_left_at_the_store_can_be_marked_picked_up_later_without_touching_stock(): void
    {
        $this->sell(['pickup' => 'later'])->assertSessionHasNoErrors();
        $sale = Sale::firstOrFail();
        $this->assertSame('waiting', $sale->pickupStatus());
        $this->assertEquals(18, $this->stock());

        $this->get(route('sale.sales.index', ['pickup' => 'waiting']))->assertOk()->assertSee($sale->sale_number)->assertSee('Belum Diambil');
        $this->get(route('sale.sales.index', ['pickup' => 'picked_up']))->assertOk()->assertDontSee($sale->sale_number);
        $this->get(route('sale.sales.show', $sale))->assertOk()->assertSee('Tandai Sudah Diambil');
        // Badge di daftar langsung bisa diklik dan kembali ke daftar dengan filter yang sama.
        $this->get(route('sale.sales.index'))->assertOk()->assertSee('Klik untuk tandai sudah diambil')
            ->assertSee('action="'.route('sale.sales.pickup', $sale).'"', false);
        $this->get(route('sale.sales.print', ['sale' => $sale, 'popup' => 1]))->assertOk()->assertSee('BARANG BELUM DIAMBIL');

        $this->travelTo(Carbon::parse('2026-12-05 09:30:00', 'Asia/Jakarta'));
        $listUrl = route('sale.sales.index', ['pickup' => 'waiting']);
        $this->from($listUrl)->post(route('sale.sales.pickup', $sale))->assertRedirect($listUrl)->assertSessionHas('success');
        $sale->refresh();
        $this->get(route('sale.sales.index'))->assertOk()->assertDontSee('Klik untuk tandai sudah diambil')->assertSee('Sudah Diambil');
        $this->assertSame('picked_up', $sale->pickupStatus());
        $this->assertSame('2026-12-05 09:30:00', $sale->picked_up_at->format('Y-m-d H:i:s'));
        $this->assertEquals(18, $this->stock());
        $this->get(route('sale.sales.print', ['sale' => $sale, 'popup' => 1]))->assertOk()->assertDontSee('BARANG BELUM DIAMBIL');

        // Menandai dua kali tidak mengubah waktu serah yang pertama.
        $this->post(route('sale.sales.pickup', $sale))->assertSessionHas('error');
        $this->assertSame('2026-12-05 09:30:00', $sale->fresh()->picked_up_at->format('Y-m-d H:i:s'));
    }

    public function test_pending_sale_cannot_be_picked_up_until_paid_and_payment_can_choose_pickup(): void
    {
        $this->sell(['sale_status' => 'pending', 'amount_paid' => '0', 'pickup' => 'now'])->assertSessionHasNoErrors();
        $sale = Sale::firstOrFail();
        $this->assertSame('waiting', $sale->pickupStatus());
        $this->assertNull($sale->picked_up_at);

        $this->post(route('sale.sales.pickup', $sale))->assertSessionHas('error');
        $this->assertNull($sale->fresh()->picked_up_at);
        // Transaksi pending tetap badge biasa karena belum boleh diserahkan.
        $this->get(route('sale.sales.index'))->assertOk()->assertSee('Belum Diambil')->assertDontSee('Klik untuk tandai sudah diambil');

        $this->post(route('sale.sales.complete', $sale), ['payment_method' => 'tunai', 'amount_paid' => '140.000',
            'payment_confirmed' => 1, 'pickup' => 'later'])->assertSessionHasNoErrors();
        $this->assertSame('waiting', $sale->fresh()->pickupStatus());
        $this->assertSame('paid', $sale->fresh()->status);

        $this->sell(['sale_status' => 'pending', 'amount_paid' => '0']);
        $second = Sale::latest('id')->firstOrFail();
        $this->post(route('sale.sales.complete', $second), ['payment_method' => 'tunai', 'amount_paid' => '140.000', 'payment_confirmed' => 1]);
        $this->assertSame('picked_up', $second->fresh()->pickupStatus());
    }

    public function test_cancelled_sale_has_no_pickup_status_and_other_cashiers_cannot_mark_it(): void
    {
        $this->sell(['sale_status' => 'pending', 'amount_paid' => '0']);
        $sale = Sale::firstOrFail();
        $this->post(route('sale.sales.cancel', $sale));
        $this->assertNull($sale->fresh()->pickupStatus());
        $this->get(route('sale.sales.index', ['pickup' => 'waiting']))->assertOk()->assertDontSee($sale->sale_number);

        $this->sell(['pickup' => 'later']);
        $paid = Sale::latest('id')->firstOrFail();
        $this->actingAs(User::create(['name' => 'Kasir Lain', 'email' => 'pickup-other@example.com', 'password' => 'password', 'role' => 'kasir']));
        $this->post(route('sale.sales.pickup', $paid))->assertForbidden();
        $this->actingAs(User::create(['name' => 'Gudang', 'email' => 'pickup-gudang@example.com', 'password' => 'password', 'role' => 'staf_gudang']));
        $this->post(route('sale.sales.pickup', $paid))->assertForbidden();
        $this->assertNull($paid->fresh()->picked_up_at);
    }
}
