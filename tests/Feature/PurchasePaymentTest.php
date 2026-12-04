<?php

namespace Tests\Feature;

use App\Models\{Category, Location, Product, PurchaseOrder, PurchasePayment, Supplier, Unit, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

// Pembayaran atas pembelian: tagihan PO bisa dibayar sekaligus atau dicicil, dan status bayarnya dihitung otomatis.
class PurchasePaymentTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private Supplier $supplier;
    private Product $product;
    private int $dusId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now('Asia/Jakarta')->setDate(2026, 12, 4)->setTime(10, 0));
        $this->owner = User::create(['name' => 'Owner', 'email' => 'payment@test.com', 'password' => 'password', 'role' => 'owner']);
        $this->actingAs($this->owner);
        $this->supplier = Supplier::create(['name' => 'CV Eka Setia Jaya']);
        $location = Location::create(['name' => 'Toko']);
        $dus = Unit::create(['name' => 'Dus']);
        $pcs = Unit::create(['name' => 'Pcs']);
        $this->post(route('master.products.store'), [
            'name' => 'Biskuit', 'category_id' => Category::create(['name' => 'Snack'])->id, 'is_active' => 1,
            'base_unit_index' => 1, 'default_purchase_unit_index' => 0, 'default_sale_unit_index' => 1,
            'supplier_ids' => [$this->supplier->id],
            'locations' => [$location->id => '0'], 'location_units' => [$location->id => 1],
            'product_units' => [
                ['unit_id' => $dus->id, 'contains_quantity' => 12, 'contains_unit_index' => 1, 'sell_price' => 60000],
                ['unit_id' => $pcs->id, 'contains_quantity' => 1, 'contains_unit_index' => '', 'sell_price' => 6000],
            ],
        ])->assertSessionHasNoErrors();
        $this->product = Product::firstOrFail();
        $this->dusId = $this->product->productUnits()->where('unit_id', $dus->id)->value('id');
    }

    // PO 2 Dus x Rp50.000 = tagihan Rp100.000.
    private function order(string $status = 'pending', float $received = 0): PurchaseOrder
    {
        $order = PurchaseOrder::create(['po_number' => 'PO-PAY-'.PurchaseOrder::count(), 'supplier_id' => $this->supplier->id,
            'order_date' => '2026-12-01', 'status' => $status, 'created_by' => $this->owner->id]);
        $order->items()->create(['product_id' => $this->product->id, 'product_unit_id' => $this->dusId,
            'quantity_ordered' => 2, 'quantity_received' => $received, 'buy_price' => 50000]);

        return $order->fresh();
    }

    private function pay(PurchaseOrder $order, string $amount, array $extra = [])
    {
        return $this->post(route('purchase.payments.store'), $extra + [
            'submission_token' => (string) str()->uuid(), 'purchase_order_id' => $order->id,
            'payment_date' => '2026-12-04', 'amount' => $amount, 'payment_method' => 'transfer',
        ]);
    }

    public function test_installments_move_status_from_unpaid_to_partial_to_paid(): void
    {
        $order = $this->order();
        $this->assertSame('unpaid', $order->paymentStatus());
        $this->assertEquals(100000, $order->outstandingAmount());

        $this->pay($order, '40000')->assertSessionHasNoErrors()->assertRedirect(route('purchase.payments.index'));
        $order->refresh();
        $this->assertSame('partial', $order->paymentStatus());
        $this->assertEquals(60000, $order->outstandingAmount());
        $this->assertSame('BY/2026/12/000001', PurchasePayment::firstOrFail()->payment_number);

        // Masih tampil di tagihan belum lunas, dengan sisa Rp60.000.
        $this->get(route('purchase.payments.index'))->assertOk()
            ->assertSee($order->po_number)->assertSee('Dibayar Sebagian')->assertSee('Rp 60.000', false);

        $this->pay($order, '60000', ['from' => 'order'])->assertSessionHasNoErrors()
            ->assertRedirect(route('purchase.orders.show', $order))->assertSessionHas('success', fn ($message) => str_contains($message, 'sudah lunas'));
        $order->refresh();
        $this->assertSame('paid', $order->paymentStatus());
        $this->assertEquals(0, $order->outstandingAmount());

        $this->get(route('purchase.payments.index'))->assertOk()->assertSee('Tidak ada tagihan yang belum lunas.')
            ->assertViewHas('records', fn ($records) => $records->total() === 0);
        $this->get(route('purchase.payments.index', ['tab' => 'history']))->assertOk()->assertSee('BY/2026/12/000001')->assertSee('BY/2026/12/000002');
        $this->get(route('purchase.orders.index'))->assertOk()->assertSee('Status Bayar')->assertSee('Lunas');
        $this->get(route('purchase.orders.show', $order))->assertOk()->assertSee('Pembayaran')->assertDontSee('Catat Pembayaran');
    }

    public function test_overpayment_draft_orders_and_dates_before_the_po_are_rejected(): void
    {
        $order = $this->order();
        $this->pay($order, '100000.01')->assertSessionHasErrors('amount');
        $this->pay($order, '1000', ['payment_date' => '2026-11-30'])->assertSessionHasErrors('payment_date');
        $this->pay($order, '1000', ['payment_date' => '2026-12-05'])->assertSessionHasErrors('payment_date');

        $draft = $this->order('draft');
        $this->assertNull($draft->paymentStatus());
        $this->from(route('purchase.orders.show', $draft))->get(route('purchase.payments.create', ['purchase_order_id' => $draft->id]))
            ->assertRedirect(route('purchase.orders.show', $draft))->assertSessionHas('error');
        $this->pay($draft, '1000')->assertSessionHasErrors('amount');
        $this->assertSame(0, PurchasePayment::count());
    }

    public function test_cancelled_payment_is_kept_but_no_longer_counts(): void
    {
        $order = $this->order();
        $this->pay($order, '100000')->assertSessionHasNoErrors();
        $payment = PurchasePayment::firstOrFail();
        $this->assertSame('paid', $order->fresh()->paymentStatus());

        $this->post(route('purchase.payments.cancel', $payment))->assertSessionHasErrors('void_reason');
        $this->post(route('purchase.payments.cancel', $payment), ['void_reason' => 'Salah nominal'])->assertSessionHasNoErrors();
        $this->assertNotNull($payment->fresh()->voided_at);
        $this->assertSame('unpaid', $order->fresh()->paymentStatus());
        $this->post(route('purchase.payments.cancel', $payment), ['void_reason' => 'Ulang'])->assertStatus(409);

        $this->get(route('purchase.payments.index', ['tab' => 'history']))->assertOk()->assertSee('Dibatalkan')->assertSee('Salah nominal');
        $this->assertDatabaseHas('audit_logs', ['module' => 'purchase_payment', 'action' => 'void']);
    }

    public function test_closed_order_is_billed_only_for_received_goods(): void
    {
        $order = $this->order('closed', 1);
        $this->assertEquals(50000, $order->billAmount());
        $this->pay($order, '50000.01')->assertSessionHasErrors('amount');
        $this->pay($order, '50000')->assertSessionHasNoErrors();
        $this->assertSame('paid', $order->fresh()->paymentStatus());
    }

    public function test_same_form_submitted_twice_records_one_payment(): void
    {
        $order = $this->order();
        $token = (string) str()->uuid();
        $this->pay($order, '10000', ['submission_token' => $token])->assertSessionHasNoErrors();
        $this->pay($order, '10000', ['submission_token' => $token])->assertSessionHasNoErrors();
        $this->assertSame(1, PurchasePayment::count());
    }

    public function test_paid_order_cannot_be_cancelled_until_payment_is_cancelled(): void
    {
        $order = $this->order();
        $this->pay($order, '10000')->assertSessionHasNoErrors();
        $this->assertFalse($order->fresh()->canCancel());
        $this->post(route('purchase.orders.cancel', $order), ['reason' => 'Tidak jadi'])->assertStatus(409);

        $this->post(route('purchase.payments.cancel', PurchasePayment::firstOrFail()), ['void_reason' => 'Batal pesan']);
        $this->post(route('purchase.orders.cancel', $order), ['reason' => 'Tidak jadi'])->assertSessionHasNoErrors();
        $this->assertSame('cancelled', $order->fresh()->status);
    }

    public function test_proof_is_stored_and_can_be_downloaded(): void
    {
        Storage::fake('local');
        $order = $this->order();
        $this->pay($order, '10000', ['proof' => UploadedFile::fake()->create('bukti.pdf', 10, 'application/pdf')])->assertSessionHasNoErrors();
        $payment = PurchasePayment::firstOrFail();
        Storage::disk('local')->assertExists($payment->proof_path);
        $this->get(route('purchase.payments.proof', $payment))->assertOk();
    }

    public function test_menu_and_access_follow_the_payment_permission(): void
    {
        $this->get(route('purchase.payments.index'))->assertOk()->assertSee('Pembayaran Pembelian');
        $order = $this->order();
        $this->get(route('purchase.orders.show', $order))->assertOk()->assertSee('Catat Pembayaran')->assertSee('Belum Dibayar');

        foreach (['kasir', 'staf_gudang'] as $role) {
            $this->actingAs(User::create(['name' => $role, 'email' => "$role-payment@test.com", 'password' => 'password', 'role' => $role]));
            $this->get(route('purchase.payments.index'))->assertForbidden();
            $this->pay($order, '1000')->assertForbidden();
        }
        $this->assertSame(0, PurchasePayment::count());
    }
}
