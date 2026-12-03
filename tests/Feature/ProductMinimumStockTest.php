<?php

namespace Tests\Feature;

use App\Models\{Category, Location, Product, ProductLocation, Stock, Unit, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProductMinimumStockTest extends TestCase
{
    use RefreshDatabase;

    private Location $warehouse;
    private Location $store;
    private Product $product;
    private Product $otherProduct;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::create([
            'name' => 'Owner', 'email' => 'minimum-stock@example.com', 'password' => 'password', 'role' => 'owner',
        ]));
        $dus = Unit::create(['name' => 'Dus']);
        $pcs = Unit::create(['name' => 'Pcs']);
        $category = Category::create(['name' => 'Sembako']);
        $this->warehouse = Location::create(['name' => 'Gudang']);
        $this->store = Location::create(['name' => 'Toko']);

        // Buat barang lewat form biasa: Dus berisi 10 Pcs, hanya aktif di Gudang.
        foreach (['Mie Instan', 'Kopi Sachet'] as $name) {
            $this->post(route('master.products.store'), [
                'name' => $name, 'category_id' => $category->id, 'is_active' => 1, 'is_expirable' => 0,
                'base_unit_index' => 1, 'default_purchase_unit_index' => 0, 'default_sale_unit_index' => 1,
                'active_locations' => [$this->warehouse->id],
                'locations' => [$this->warehouse->id => 2], 'location_units' => [$this->warehouse->id => 0],
                'product_units' => [
                    ['unit_id' => $dus->id, 'contains_quantity' => 10, 'contains_unit_index' => 1, 'buy_price' => 30000, 'sell_price' => 35000],
                    ['unit_id' => $pcs->id, 'contains_quantity' => 1, 'contains_unit_index' => '', 'buy_price' => 3000, 'sell_price' => 3500],
                ],
            ])->assertSessionHasNoErrors();
        }
        $this->product = Product::where('name', 'Mie Instan')->firstOrFail();
        $this->otherProduct = Product::where('name', 'Kopi Sachet')->firstOrFail();
    }

    private function unitId(Product $product, string $unitName): int
    {
        return $product->productUnits()->whereHas('unit', fn ($query) => $query->where('name', $unitName))->value('id');
    }

    public function test_product_list_links_to_minimum_stock_table_with_all_products_and_locations(): void
    {
        $this->get(route('master.products.index'))->assertOk()
            ->assertSee(route('master.products.minimum-stock'), false)
            ->assertSee('Kelola Stok Minimum');

        $page = $this->get(route('master.products.minimum-stock'))->assertOk()
            ->assertSee('Mie Instan')->assertSee('Kopi Sachet')
            ->assertSee('Gudang')->assertSee('Toko')
            ->assertSee('name="items['.$this->product->id.'][locations]['.$this->store->id.']"', false);

        // Minimum 20 Pcs tampil sebagai 2 Dus, dan Toko tampil sebagai gudang yang belum aktif.
        $row = $page->viewData('rows')[$this->product->id];
        $this->assertSame($this->unitId($this->product, 'Dus'), $row['product_unit_id']);
        $this->assertSame('2', $row['locations'][$this->warehouse->id]['value']);
        $this->assertFalse($row['locations'][$this->store->id]['active']);
    }

    public function test_saving_converts_selected_unit_and_filling_a_new_location_activates_it(): void
    {
        $this->from(route('master.products.minimum-stock'))
            ->put(route('master.products.minimum-stock.update'), ['items' => [
                $this->product->id => [
                    'product_unit_id' => $this->unitId($this->product, 'Dus'),
                    'min_stock_total' => 5,
                    'locations' => [$this->warehouse->id => 3, $this->store->id => 1],
                ],
            ]])
            ->assertRedirect(route('master.products.minimum-stock'))
            ->assertSessionHasNoErrors();

        $this->assertEquals(50, $this->product->fresh()->min_stock_total);
        $this->assertEquals(30, ProductLocation::where(['product_id' => $this->product->id, 'location_id' => $this->warehouse->id])->value('min_stock'));
        $this->assertEquals(10, ProductLocation::where(['product_id' => $this->product->id, 'location_id' => $this->store->id])->value('min_stock'));
        $this->assertTrue(Stock::where(['product_id' => $this->product->id, 'location_id' => $this->store->id])->exists());

        // Barang yang tidak dikirim tidak ikut berubah.
        $this->assertEquals(20, ProductLocation::where(['product_id' => $this->otherProduct->id, 'location_id' => $this->warehouse->id])->value('min_stock'));
    }

    public function test_changes_from_several_pages_are_saved_together_and_the_page_is_told_to_forget_them(): void
    {
        // Hanya satu barang tampil di hasil pencarian, tetapi perubahan dari halaman lain ikut dikirim.
        $this->get(route('master.products.minimum-stock', ['search' => 'Mie']))->assertOk()
            ->assertSee('data-product-id="'.$this->product->id.'"', false)
            ->assertDontSee('data-product-id="'.$this->otherProduct->id.'"', false);

        $this->from(route('master.products.minimum-stock', ['search' => 'Mie']))
            ->put(route('master.products.minimum-stock.update'), ['items' => [
                $this->product->id => [
                    'product_unit_id' => $this->unitId($this->product, 'Pcs'),
                    'locations' => [$this->warehouse->id => 7],
                ],
                $this->otherProduct->id => [
                    'product_unit_id' => $this->unitId($this->otherProduct, 'Pcs'),
                    'locations' => [$this->warehouse->id => 8],
                ],
            ]])
            ->assertRedirect(route('master.products.minimum-stock', ['search' => 'Mie']))
            ->assertSessionHas('minimum_stock_saved', true);

        $this->assertEquals(7, ProductLocation::where(['product_id' => $this->product->id, 'location_id' => $this->warehouse->id])->value('min_stock'));
        $this->assertEquals(8, ProductLocation::where(['product_id' => $this->otherProduct->id, 'location_id' => $this->warehouse->id])->value('min_stock'));
    }

    public function test_empty_location_means_inactive_and_zero_keeps_it_active(): void
    {
        $this->put(route('master.products.minimum-stock.update'), ['items' => [
            $this->product->id => [
                'product_unit_id' => $this->unitId($this->product, 'Pcs'),
                'min_stock_total' => '',
                'locations' => [$this->warehouse->id => '', $this->store->id => '0'],
            ],
        ]])->assertSessionHasNoErrors();

        // Gudang yang dikosongkan menjadi tidak aktif; gudang yang diisi 0 menjadi aktif dengan minimum 0.
        $this->assertFalse(ProductLocation::where(['product_id' => $this->product->id, 'location_id' => $this->warehouse->id])->exists());
        $this->assertEquals(0, ProductLocation::where(['product_id' => $this->product->id, 'location_id' => $this->store->id])->value('min_stock'));
    }

    public function test_location_with_stock_cannot_be_deactivated(): void
    {
        Stock::where(['product_id' => $this->product->id, 'location_id' => $this->warehouse->id])->update(['quantity' => 25]);

        $this->put(route('master.products.minimum-stock.update'), ['items' => [
            $this->product->id => [
                'product_unit_id' => $this->unitId($this->product, 'Pcs'),
                'locations' => [$this->warehouse->id => ''],
            ],
        ]])->assertSessionHasErrors('items.'.$this->product->id.'.locations.'.$this->warehouse->id);

        $this->assertTrue(ProductLocation::where(['product_id' => $this->product->id, 'location_id' => $this->warehouse->id])->exists());
        $this->assertStringContainsString('2 Dus 5 Pcs', session('errors')->first('items.'.$this->product->id.'.locations.'.$this->warehouse->id));
    }

    public function test_invalid_values_or_foreign_units_are_rejected_without_saving(): void
    {
        $this->put(route('master.products.minimum-stock.update'), ['items' => [
            $this->product->id => [
                'product_unit_id' => $this->unitId($this->product, 'Pcs'),
                'locations' => [$this->warehouse->id => -1],
            ],
        ]])->assertSessionHasErrors('items.'.$this->product->id.'.locations.'.$this->warehouse->id);

        $this->put(route('master.products.minimum-stock.update'), ['items' => [
            $this->product->id => [
                'product_unit_id' => $this->unitId($this->otherProduct, 'Dus'),
                'locations' => [$this->warehouse->id => 9],
            ],
        ]])->assertSessionHasErrors('items.'.$this->product->id.'.product_unit_id');

        $this->assertEquals(20, ProductLocation::where(['product_id' => $this->product->id, 'location_id' => $this->warehouse->id])->value('min_stock'));
    }

    public function test_users_without_product_edit_permission_cannot_open_or_save_the_table(): void
    {
        $this->actingAs(User::create([
            'name' => 'Kasir', 'email' => 'kasir-minimum@example.com', 'password' => 'password', 'role' => 'kasir',
        ]));

        $this->get(route('master.products.minimum-stock'))->assertForbidden();
        $this->put(route('master.products.minimum-stock.update'), ['items' => [
            $this->product->id => ['product_unit_id' => $this->unitId($this->product, 'Pcs'), 'locations' => [$this->warehouse->id => 1]],
        ]])->assertForbidden();
    }
}
