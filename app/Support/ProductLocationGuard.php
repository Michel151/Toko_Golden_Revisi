<?php

namespace App\Support;

use App\Models\Location;
use App\Models\Product;
use Illuminate\Validation\ValidationException;

class ProductLocationGuard
{
    // Barang tidak boleh dinonaktifkan dari gudang yang masih menyimpan stoknya,
    // agar barang tersebut tetap muncul di stock opname, kartu stok, dan notifikasi gudang itu.
    public static function ensureCanDeactivate(Product $product, iterable $locationIds, callable $errorKey): void
    {
        $messages = [];
        foreach ($locationIds as $locationId) {
            $quantity = $product->stockAt((int) $locationId);
            if ($quantity <= 0) continue;
            $product->loadMissing('productUnits.unit');
            $location = Location::find($locationId)?->name ?? 'Gudang';
            $messages[$errorKey((int) $locationId)] = "{$product->name} masih memiliki stok "
                . $product->displayStock($quantity) . " di {$location}. Kosongkan stoknya lewat transfer atau stock opname sebelum menonaktifkan gudang ini.";
        }

        if ($messages) throw ValidationException::withMessages($messages);
    }
}
