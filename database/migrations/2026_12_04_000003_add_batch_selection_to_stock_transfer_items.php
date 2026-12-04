<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_transfer_items', function (Blueprint $table) {
            // fefo = batch dipilih otomatis, manual = batch dipilih petugas; kosong untuk barang tanpa kedaluwarsa atau data lama.
            $table->string('batch_selection', 10)->nullable()->after('expiry_details');
        });
    }

    public function down(): void
    {
        Schema::table('stock_transfer_items', function (Blueprint $table) {
            $table->dropColumn('batch_selection');
        });
    }
};
