<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// Peringatan barang yang harga jualnya sama dengan atau di bawah harga beli terakhir, di Master Barang dan dashboard owner.
class ProductPriceWarningTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private Unit $dus;
    private Unit $botol;
    private Category $category;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::create(['name' => 'Owner', 'email' => 'price-warning@example.com', 'password' => 'password', 'role' => 'owner']);
        $this->dus = Unit::create(['name' => 'Dus']);
        $this->botol = Unit::create(['name' => 'Botol']);
        $this->category = Category::create(['name' => 'Bumbu']);
    }

    // Barang dengan dua satuan: 1 Dus = 24 Botol, harga beli terakhir per Dus menjadi acuan modal.
    private function product(string $name, float $buyDus, float $sellDus, float $sellBotol, bool $active = true): Product
    {
        $product = Product::create(['name' => $name, 'category_id' => $this->category->id, 'buy_unit_id' => $this->dus->id,
            'buy_price' => $buyDus, 'sell_price_wholesale' => $sellDus, 'is_active' => $active, 'is_expirable' => false]);
        ProductUnit::create(['product_id' => $product->id, 'unit_id' => $this->dus->id, 'conversion_to_base' => 24,
            'buy_price' => $buyDus, 'sell_price' => $sellDus, 'is_default_purchase' => true]);
        ProductUnit::create(['product_id' => $product->id, 'unit_id' => $this->botol->id, 'conversion_to_base' => 1,
            'buy_price' => round($buyDus / 24, 2), 'sell_price' => $sellBotol, 'is_base_unit' => true, 'is_default_sale' => true]);

        return $product->load('productUnits.unit');
    }

    public function test_detects_units_with_sell_price_equal_to_or_below_last_buy_price(): void
    {
        $healthy = $this->product('Kecap Untung', 240000, 252000, 11000);
        $belowRetail = $this->product('Kecap Rugi Botol', 240000, 252000, 9500);
        $equalWholesale = $this->product('Kecap Impas Dus', 240000, 240000, 11000);
        $noBuyPrice = $this->product('Kecap Belum Dibeli', 0, 252000, 11000);
        $inactive = $this->product('Kecap Nonaktif', 240000, 200000, 9000, false);

        $this->assertFalse($healthy->isUnderpriced());
        $this->assertSame(['Botol'], $belowRetail->underpricedUnits()->pluck('unit.name')->all());
        $this->assertSame(['Dus'], $equalWholesale->underpricedUnits()->pluck('unit.name')->all());
        $this->assertEquals(10000, $belowRetail->lastBuyCostFor($belowRetail->productUnits->firstWhere('unit_id', $this->botol->id)));
        // Barang tanpa harga beli belum bisa dibandingkan, dan barang nonaktif tidak ikut dihitung.
        $this->assertFalse($noBuyPrice->isUnderpriced());
        $this->assertTrue($inactive->isUnderpriced());
        $this->assertEqualsCanonicalizing([$belowRetail->id, $equalWholesale->id], Product::underpricedIds());
    }

    public function test_product_list_shows_warning_badge_and_filter(): void
    {
        $this->product('Kecap Untung', 240000, 252000, 11000);
        $this->product('Kecap Rugi Botol', 240000, 252000, 9500);

        $this->actingAs($this->owner)->get(route('master.products.index'))->assertOk()
            ->assertViewHas('underpricedCount', 1)
            ->assertSee('1 barang')->assertSee('memiliki harga jual sama dengan atau di bawah harga beli terakhir')
            ->assertSee('Harga Jual ≤ Harga Beli')->assertSee('Kecap Untung');

        // Diperiksa dari data tabel karena panel notifikasi stok di layout juga menampilkan nama barang.
        $this->get(route('master.products.index', ['price_issue' => 'underpriced']))->assertOk()
            ->assertViewHas('products', fn ($products) => $products->pluck('name')->all() === ['Kecap Rugi Botol']);
    }

    public function test_product_detail_marks_underpriced_unit(): void
    {
        $product = $this->product('Kecap Rugi Botol', 240000, 252000, 9500);

        $this->actingAs($this->owner)->get(route('master.products.show', $product))->assertOk()
            ->assertSee('Harga jual pada satuan bertanda merah')
            ->assertSee('Harga jual ≤ harga beli terakhir (Rp 10.000)');

        $healthy = $this->product('Kecap Untung', 240000, 252000, 11000);
        $this->get(route('master.products.show', $healthy))->assertOk()->assertDontSee('Harga jual pada satuan bertanda merah');
    }

    public function test_owner_dashboard_links_to_filtered_products_only_when_needed(): void
    {
        $this->product('Kecap Untung', 240000, 252000, 11000);
        $this->actingAs($this->owner)->get(route('dashboard'))->assertOk()
            ->assertViewHas('underpricedCount', 0)->assertDontSee('Harga jual ≤ harga beli');

        $this->product('Kecap Impas Dus', 240000, 240000, 11000);
        $this->get(route('dashboard'))->assertOk()->assertViewHas('underpricedCount', 1)
            ->assertSee('Harga jual ≤ harga beli')->assertSee('1 barang')
            ->assertSee(route('master.products.index', ['price_issue' => 'underpriced']), false);
    }
}
