<?php

namespace Tests\Feature;

use App\Models\{Category, Location, Product, ProductLocation, Stock, Unit, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// Di form barang tidak ada centang gudang: kotak diisi (termasuk 0) = aktif, kotak kosong = tidak aktif.
class ProductLocationActivationTest extends TestCase
{
    use RefreshDatabase;

    private Location $warehouse;
    private Location $store;
    private array $payload;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::create([
            'name' => 'Owner', 'email' => 'location-activation@example.com', 'password' => 'password', 'role' => 'owner',
        ]));
        $unit = Unit::create(['name' => 'Pcs']);
        $this->warehouse = Location::create(['name' => 'Gudang']);
        $this->store = Location::create(['name' => 'Toko']);
        $this->payload = [
            'name' => 'Sabun', 'category_id' => Category::create(['name' => 'Kebersihan'])->id, 'is_active' => 1,
            'base_unit_index' => 0, 'default_purchase_unit_index' => 0, 'default_sale_unit_index' => 0,
            'product_units' => [['unit_id' => $unit->id, 'contains_quantity' => 1, 'contains_unit_index' => '', 'sell_price' => 5000]],
            'locations' => [$this->warehouse->id => '5', $this->store->id => ''],
            'location_units' => [$this->warehouse->id => 0, $this->store->id => 0],
        ];
    }

    private function active(Product $product): array
    {
        return ProductLocation::where('product_id', $product->id)->orderBy('location_id')->pluck('min_stock', 'location_id')
            ->map(fn ($value) => (float) $value)->all();
    }

    public function test_form_has_no_location_checkboxes_and_empty_inactive_fields(): void
    {
        $this->post(route('master.products.store'), $this->payload)->assertSessionHasNoErrors();
        $product = Product::firstOrFail();

        $page = $this->get(route('master.products.edit', $product))->assertOk()
            ->assertDontSee('active_locations[]', false)
            ->assertDontSee('location-active-check', false);
        $document = new \DOMDocument;
        @$document->loadHTML($page->getContent());
        $xpath = new \DOMXPath($document);
        $store = $xpath->query('//input[@name="locations['.$this->store->id.']"]')->item(0);
        $this->assertSame('', $store->getAttribute('value'));
        $this->assertStringContainsString('is-inactive', $store->getAttribute('class'));
        $this->assertFalse($store->hasAttribute('disabled'));
        $this->assertSame('5', $xpath->query('//input[@name="locations['.$this->warehouse->id.']"]')->item(0)->getAttribute('value'));
    }

    public function test_filled_fields_activate_and_empty_fields_deactivate_locations(): void
    {
        $this->post(route('master.products.store'), $this->payload)->assertSessionHasNoErrors();
        $product = Product::firstOrFail();
        $this->assertEquals([$this->warehouse->id => 5.0], $this->active($product));

        $this->put(route('master.products.update', $product), array_replace($this->payload, [
            'locations' => [$this->warehouse->id => '', $this->store->id => '0'],
        ]))->assertSessionHasNoErrors();

        $this->assertEquals([$this->store->id => 0.0], $this->active($product));
        $this->assertTrue(Stock::where(['product_id' => $product->id, 'location_id' => $this->store->id])->exists());
    }

    public function test_location_with_stock_cannot_be_emptied(): void
    {
        $this->post(route('master.products.store'), $this->payload)->assertSessionHasNoErrors();
        $product = Product::firstOrFail();
        Stock::where(['product_id' => $product->id, 'location_id' => $this->warehouse->id])->update(['quantity' => 3]);

        $this->from(route('master.products.edit', $product))->put(route('master.products.update', $product), array_replace($this->payload, [
            'locations' => [$this->warehouse->id => '', $this->store->id => ''],
        ]))->assertSessionHasErrors('locations.'.$this->warehouse->id);

        $this->assertEquals([$this->warehouse->id => 5.0], $this->active($product));
        $this->get(route('master.products.edit', $product))->assertOk()
            ->assertSee('masih memiliki stok 3 Pcs di Gudang');
    }
}
