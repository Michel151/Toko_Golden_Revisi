<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// Harga beli tidak boleh diisi dari form barang; nilainya hanya datang dari penerimaan barang atau import.
class ProductBuyPriceTest extends TestCase
{
    use RefreshDatabase;

    private function payload(): array
    {
        $this->actingAs(User::create([
            'name' => 'Owner', 'email' => 'prices@example.com',
            'password' => 'password', 'role' => 'owner',
        ]));

        $units = [];
        foreach (['Dus', 'Bal', 'Slop', 'Bungkus'] as $index => $name) {
            $units[] = [
                'unit_id' => Unit::create(['name' => $name])->id,
                'contains_quantity' => [6, 10, 10, 16][$index],
                'contains_unit_index' => $index === 3 ? '' : $index + 1,
                'conversion_to_base' => 1,
                // Harga beli yang dikirim (misalnya lewat inspect element) harus diabaikan server.
                'buy_price' => $index === 0 ? '21.120.000' : 999,
                'sell_price' => [22000000, 3600000, 360000, 36000][$index],
            ];
        }

        return [
            'name' => 'Rokok', 'category_id' => Category::create(['name' => 'Rokok'])->id,
            'base_unit_index' => 3, 'default_purchase_unit_index' => 0,
            'default_sale_unit_index' => 2, 'product_units' => $units,
        ];
    }

    // Simulasikan harga dari penerimaan barang terakhir: Rp35.200 per Bungkus.
    private function setStoredPrice(Product $product, float $baseCost): void
    {
        foreach ($product->productUnits as $unit) {
            $unit->update(['buy_price' => round($baseCost * (float) $unit->conversion_to_base, 2)]);
        }
        $product->update(['buy_price' => round($baseCost * 600, 2)]);
    }

    public function test_create_ignores_submitted_buy_prices_and_keeps_sale_prices(): void
    {
        $payload = $this->payload();
        $this->post(route('master.products.store'), $payload)
            ->assertSessionHasNoErrors()->assertRedirect(route('master.products.index'));

        $product = Product::firstOrFail();
        $this->assertEquals(0, $product->buy_price);
        foreach ([600, 100, 10, 1] as $index => $conversion) {
            $this->assertDatabaseHas('product_units', [
                'product_id' => $product->id, 'unit_id' => $payload['product_units'][$index]['unit_id'],
                'buy_price' => 0, 'sell_price' => $payload['product_units'][$index]['sell_price'],
                'conversion_to_base' => $conversion,
            ]);
        }
    }

    public function test_form_shows_buy_price_read_only_with_margin_column(): void
    {
        $this->post(route('master.products.store'), $this->payload())->assertSessionHasNoErrors();
        $product = Product::firstOrFail();
        $this->setStoredPrice($product, 35200);

        foreach (['create' => route('master.products.create'), 'edit' => route('master.products.edit', $product)] as $name => $url) {
            $page = $this->get($url)->assertOk()
                ->assertSee('Harga Beli Terakhir')->assertSee('Margin')
                ->assertDontSee('[buy_price]', false);
            $document = new \DOMDocument;
            @$document->loadHTML($page->getContent());
            $xpath = new \DOMXPath($document);
            foreach ($xpath->query('//input[contains(@class,"buy-price-display")]') as $display) {
                $this->assertTrue($display->hasAttribute('readonly'));
                $this->assertFalse($display->hasAttribute('name'));
            }
            $this->assertSame(1, $xpath->query('//table[@id="productUnitsTable"]//th[@class="d-none" and @aria-hidden="true"]')->length);
            $this->assertGreaterThan(0, $xpath->query('//input[contains(@class,"conversion-input") and @type="hidden"]')->length);
            $cost = $xpath->query('//table[@id="productUnitsTable"]')->item(0)->getAttribute('data-base-unit-cost');
            $this->assertEquals($name === 'edit' ? 35200 : 0, (float) $cost);
        }
    }

    public function test_product_list_shows_buy_and_sell_prices_in_the_same_sale_unit_with_margin(): void
    {
        $this->post(route('master.products.store'), $this->payload())->assertSessionHasNoErrors();
        $product = Product::firstOrFail();

        // Belum pernah dibeli: harga beli dan margin tampil sebagai tanda strip.
        $this->get(route('master.products.index'))->assertOk()
            ->assertSee('Rp 360.000', false)->assertDontSee('Jumlah Satuan');

        // Harga beli terakhir Rp35.200 per Bungkus; satuan jual default adalah Slop (10 Bungkus) seharga Rp360.000.
        $this->setStoredPrice($product, 35200);
        $page = $this->get(route('master.products.index'))->assertOk()->getContent();
        $text = preg_replace('/\s+/', ' ', strip_tags($page));
        $this->assertStringContainsString('Rp 352.000 /Slop', $text);
        $this->assertStringContainsString('Rp 360.000 /Slop', $text);
        $this->assertStringContainsString('2,3%', $text);
        $this->assertStringNotContainsString('Rp 21.120.000', $text);
    }

    public function test_update_keeps_stored_price_even_when_a_different_price_is_submitted(): void
    {
        $payload = $this->payload();
        $this->post(route('master.products.store'), $payload)->assertSessionHasNoErrors();
        $product = Product::firstOrFail();
        $this->setStoredPrice($product, 35200);

        $payload['default_purchase_unit_index'] = 1;
        $payload['product_units'][1]['buy_price'] = '1';
        $payload['product_units'][0]['sell_price'] = 23000000;
        $this->put(route('master.products.update', $product), $payload)->assertSessionHasNoErrors();

        $this->assertEquals(3520000, $product->fresh()->buy_price);
        foreach ([21120000, 3520000, 352000, 35200] as $index => $price) {
            $this->assertDatabaseHas('product_units', [
                'product_id' => $product->id, 'unit_id' => $payload['product_units'][$index]['unit_id'],
                'buy_price' => $price, 'sell_price' => $payload['product_units'][$index]['sell_price'],
            ]);
        }
    }

    public function test_changed_packaging_recalculates_from_stored_base_price(): void
    {
        $payload = $this->payload();
        $this->post(route('master.products.store'), $payload)->assertSessionHasNoErrors();
        $product = Product::firstOrFail();
        $this->setStoredPrice($product, 1.6670833333);

        $payload['product_units'][0]['contains_quantity'] = 8;
        $this->put(route('master.products.update', $product), $payload)->assertSessionHasNoErrors();

        foreach ([1333.67, 166.71, 16.67, 1.67] as $index => $price) {
            $this->assertDatabaseHas('product_units', [
                'unit_id' => $payload['product_units'][$index]['unit_id'], 'buy_price' => $price,
            ]);
        }
    }

    public function test_update_rejects_sell_price_below_last_buy_price_and_warns_when_equal(): void
    {
        $payload = $this->payload();
        $this->post(route('master.products.store'), $payload)->assertSessionHasNoErrors();
        $product = Product::firstOrFail();
        $this->setStoredPrice($product, 35200);

        // Bungkus dijual Rp35.000, di bawah harga beli terakhir Rp35.200: ditolak dan tidak tersimpan.
        $payload['product_units'][3]['sell_price'] = '35.000';
        $this->from(route('master.products.edit', $product))->put(route('master.products.update', $product), $payload)
            ->assertRedirect(route('master.products.edit', $product))
            ->assertSessionHasErrors(['product_units.3.sell_price' => 'Harga jual Bungkus (Rp35.000) tidak boleh di bawah harga beli terakhir (Rp35.200).']);
        $this->assertDatabaseHas('product_units', ['unit_id' => $payload['product_units'][3]['unit_id'], 'sell_price' => 36000]);

        // Harga jual sama dengan harga beli boleh disimpan, tetapi diberi peringatan di daftar barang.
        $payload['product_units'][3]['sell_price'] = '35.200';
        $this->put(route('master.products.update', $product), $payload)->assertSessionHasNoErrors()
            ->assertSessionHas('price_warning', 'Harga jual Bungkus sama dengan harga beli terakhir, sehingga tidak ada keuntungan.');
        $this->assertDatabaseHas('product_units', ['unit_id' => $payload['product_units'][3]['unit_id'], 'sell_price' => 35200]);
        $this->get(route('master.products.index'))->assertSee('Harga jual Bungkus sama dengan harga beli terakhir');

        // Harga di atas harga beli tidak memunculkan peringatan.
        $payload['product_units'][3]['sell_price'] = '36.000';
        $this->put(route('master.products.update', $product), $payload)->assertSessionHasNoErrors()->assertSessionMissing('price_warning');
    }

    public function test_new_product_without_buy_price_is_not_blocked_by_price_validation(): void
    {
        $payload = $this->payload();
        $payload['product_units'][3]['sell_price'] = 0;
        $this->post(route('master.products.store'), $payload)->assertSessionHasNoErrors();
    }
}
