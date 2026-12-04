<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales', function (Blueprint $table) {
            $table->dateTime('picked_up_at')->nullable()->after('hold_until')->index()->comment('Waktu barang diserahkan ke pembeli (WIB)');
            $table->foreignId('picked_up_by')->nullable()->after('picked_up_at')->constrained('users')->nullOnDelete();
        });

        // Transaksi lunas sebelum fitur ini dianggap sudah diambil karena barang selama ini langsung dibawa pembeli.
        DB::table('sales')->where('status', 'paid')->update([
            'picked_up_at' => DB::raw('created_at'),
            'picked_up_by' => DB::raw('created_by'),
        ]);
    }

    public function down(): void
    {
        Schema::table('sales', function (Blueprint $table) {
            $table->dropConstrainedForeignId('picked_up_by');
            $table->dropColumn('picked_up_at');
        });
    }
};
