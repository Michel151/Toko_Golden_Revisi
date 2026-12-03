<?php

namespace App\Http\Controllers\MasterData;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Location;
use App\Models\Product;
use App\Models\ProductLocation;
use App\Models\Stock;
use App\Support\ProductLocationGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ProductMinimumStockController extends Controller
{
    // Menampilkan tabel stok minimum banyak barang untuk semua gudang sekaligus.
    public function edit(Request $request)
    {
        $query = Product::with(['category', 'productUnits.unit', 'productLocations']);

        if ($request->filled('search')) {
            $query->where(function ($query) use ($request) {
                $query->where('name', 'like', '%' . $request->search . '%')
                    ->orWhere('barcode', 'like', '%' . $request->search . '%');
            });
        }
        if ($request->filled('category_id')) {
            $query->where('category_id', $request->category_id);
        }
        if ($request->filled('status')) {
            $query->where('is_active', $request->status === 'active');
        }

        $products   = $query->orderBy('name')->orderBy('id')->paginate(25)->withQueryString();
        $categories = Category::orderBy('name')->get();
        $locations  = Location::orderBy('name')->get();

        // Siapkan satuan dan angka yang tampil di setiap baris barang.
        $rows = $products->getCollection()->mapWithKeys(fn (Product $product) => [
            $product->id => $this->displayRow($product, $locations),
        ]);

        return view('master.products.minimum-stock', compact('products', 'categories', 'locations', 'rows'));
    }

    // Menyimpan stok minimum dari baris barang yang diubah pada tabel.
    public function update(Request $request)
    {
        $request->validate([
            'items'                     => 'required|array|min:1',
            'items.*.product_unit_id'   => 'required|integer',
            'items.*.min_stock_total'   => 'nullable|numeric|min:0',
            'items.*.locations'         => 'nullable|array',
            'items.*.locations.*'       => 'nullable|numeric|min:0',
        ], [
            'items.required'            => 'Belum ada stok minimum yang diubah.',
            'items.*.min_stock_total.numeric' => 'Min. total harus berupa angka.',
            'items.*.min_stock_total.min'     => 'Min. total tidak boleh kurang dari 0.',
            'items.*.locations.*.numeric'     => 'Stok minimum gudang harus berupa angka.',
            'items.*.locations.*.min'         => 'Stok minimum gudang tidak boleh kurang dari 0.',
        ]);

        $items       = collect($request->input('items'));
        $products    = Product::with(['productUnits', 'productLocations'])->whereIn('id', $items->keys())->get()->keyBy('id');
        $locationIds = Location::pluck('id')->map(fn ($id) => (int) $id)->all();

        if ($products->count() !== $items->count()) {
            throw ValidationException::withMessages(['items' => 'Ada barang yang tidak ditemukan. Muat ulang halaman lalu coba lagi.']);
        }

        DB::transaction(function () use ($items, $products, $locationIds) {
            foreach ($items as $productId => $item) {
                $product     = $products[$productId];
                $productUnit = $product->productUnits->firstWhere('id', (int) $item['product_unit_id']);

                if (! $productUnit) {
                    throw ValidationException::withMessages([
                        "items.{$productId}.product_unit_id" => "Satuan untuk {$product->name} tidak valid.",
                    ]);
                }

                // Angka diisi dalam satuan pilihan, lalu disimpan dalam satuan dasar.
                $conversion = max((float) $productUnit->conversion_to_base, 1.0);

                $product->update(['min_stock_total' => (float) ($item['min_stock_total'] ?? 0) * $conversion]);

                $activeLocations = $product->productLocations->keyBy('location_id');
                foreach ($item['locations'] ?? [] as $locationId => $quantity) {
                    $locationId = (int) $locationId;
                    if (! in_array($locationId, $locationIds, true)) {
                        throw ValidationException::withMessages([
                            "items.{$productId}.locations" => 'Ada gudang yang tidak ditemukan. Muat ulang halaman lalu coba lagi.',
                        ]);
                    }

                    // Kotak kosong berarti tidak aktif: gudang aktif yang dikosongkan dinonaktifkan,
                    // kecuali gudang itu masih menyimpan stok barang tersebut.
                    $isFilled = $quantity !== null && $quantity !== '';
                    if (! $isFilled) {
                        if ($activeLocations->has($locationId)) {
                            ProductLocationGuard::ensureCanDeactivate($product, [$locationId], fn ($id) => "items.{$productId}.locations.{$id}");
                            $activeLocations[$locationId]->delete();
                        }
                        continue;
                    }

                    // Mengisi angka di gudang baru otomatis mengaktifkan barang di gudang tersebut.
                    ProductLocation::updateOrCreate(
                        ['product_id' => $product->id, 'location_id' => $locationId],
                        ['min_stock'  => (float) $quantity * $conversion]
                    );

                    Stock::firstOrCreate(
                        ['product_id' => $product->id, 'location_id' => $locationId],
                        ['quantity'   => 0]
                    );
                }
            }
        });

        // Penanda ini membuat halaman mengosongkan perubahan yang diingat sementara di browser.
        return back()
            ->with('success', 'Stok minimum ' . $items->count() . ' barang berhasil disimpan.')
            ->with('minimum_stock_saved', true);
    }

    // Memilih satu satuan per barang agar semua angka minimum tampil sebagai bilangan bulat jika memungkinkan.
    private function displayRow(Product $product, $locations): array
    {
        $units = $product->productUnits
            ->sortByDesc(fn ($productUnit) => (float) $productUnit->conversion_to_base)
            ->values();
        $baseUnit = $units->firstWhere('is_base_unit', true) ?? $units->last();

        $productLocations = $product->productLocations->keyBy('location_id');
        $values = collect([(float) $product->min_stock_total])
            ->merge($productLocations->map(fn ($productLocation) => (float) $productLocation->min_stock))
            ->filter(fn ($value) => $value > 0);

        $selectedUnit = $units->first(function ($productUnit) use ($values) {
            $conversion = (float) $productUnit->conversion_to_base;

            return $conversion > 0 && $values->isNotEmpty()
                && $values->every(fn ($value) => abs(fmod($value, $conversion)) < 0.0001);
        }) ?? $baseUnit;

        $conversion = max((float) ($selectedUnit->conversion_to_base ?? 1), 1.0);
        $format = fn ($value) => rtrim(rtrim(number_format((float) $value / $conversion, 4, '.', ''), '0'), '.');

        return [
            'units'           => $units,
            'product_unit_id' => $selectedUnit?->id,
            'min_stock_total' => $format($product->min_stock_total),
            'locations'       => $locations->mapWithKeys(fn ($location) => [
                $location->id => $productLocations->has($location->id)
                    ? ['active' => true, 'value' => $format($productLocations[$location->id]->min_stock)]
                    : ['active' => false, 'value' => ''],
            ])->all(),
        ];
    }
}
