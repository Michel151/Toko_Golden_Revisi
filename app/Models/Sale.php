<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;

class Sale extends Model
{
    protected $fillable = [
        'sale_number',
        'customer_name',
        'sale_date',
        'sale_time',
        'total_amount',
        'payment_method',
        'amount_paid',
        'change_amount',
        'status',
        'hold_until',
        'picked_up_at',
        'picked_up_by',
        'created_by',
    ];

    public const PICKUP_LABELS = ['picked_up' => 'Sudah Diambil', 'waiting' => 'Belum Diambil'];
    public const PICKUP_COLORS = ['picked_up' => 'success', 'waiting' => 'warning text-dark'];

    protected $casts = [
        'sale_date'     => 'date',
        'total_amount'  => 'decimal:2',
        'amount_paid'   => 'decimal:2',
        'change_amount' => 'decimal:2',
        'hold_until' => 'datetime',
        'picked_up_at' => 'datetime',
    ];

    // Mengambil pengguna yang membuat transaksi penjualan.
    public function createdBy()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    // Mengambil petugas yang menyerahkan barang kepada pembeli.
    public function pickedUpBy()
    {
        return $this->belongsTo(User::class, 'picked_up_by');
    }

    // Status pengambilan barang; transaksi batal tidak memiliki status karena stoknya sudah dikembalikan.
    public function pickupStatus(): ?string
    {
        if (! in_array($this->status, ['paid', 'pending'], true)) {
            return null;
        }

        return $this->picked_up_at ? 'picked_up' : 'waiting';
    }

    // Barang hanya boleh diserahkan setelah transaksi lunas dan belum pernah diambil.
    public function canBePickedUp(): bool
    {
        return $this->status === 'paid' && ! $this->picked_up_at;
    }

    // Membatasi query ke transaksi yang barangnya masih menunggu diambil pembeli.
    public function scopeAwaitingPickup($query)
    {
        return $query->whereIn('status', ['paid', 'pending'])->whereNull('picked_up_at');
    }

    // Memeriksa apakah pengguna boleh mengakses transaksi ini berdasarkan kepemilikan kasir.
    public function isAccessibleBy(User $user): bool
    {
        return ! $user->isKasir() || (int) $this->created_by === (int) $user->id;
    }

    // Menyiapkan teks jam transaksi atau keterangan jika jam belum tercatat.
    public function getTransactionTimeLabelAttribute(): string
    {
        return $this->sale_time ? $this->sale_time.' WIB' : 'Jam tidak tercatat';
    }

    // Mengambil seluruh rincian barang pada transaksi penjualan ini.
    public function items()
    {
        return $this->hasMany(SaleItem::class);
    }

    // Membatasi query penjualan ke transaksi yang sudah lunas.
    public function scopePaid($query)
    {
        return $query->where('status', 'paid');
    }

    // Membuat nomor invoice berdasarkan bulan dan urutan penjualan terakhir.
    public static function generateSaleNumber(?\DateTimeInterface $issuedAt = null): string
    {
        $date = $issuedAt ? Carbon::instance($issuedAt)->setTimezone('Asia/Jakarta') : now('Asia/Jakarta');
        $prefix = 'INV/'.$date->format('Y/m').'/';

        $current = static::where('sale_number', 'like', "{$prefix}%")
            ->selectRaw('MAX(CAST(SUBSTR(sale_number, 13) AS DECIMAL(20,0))) AS sequence')->value('sequence');
        $seq = (int) $current + 1;
        return $prefix . str_pad($seq, 6, '0', STR_PAD_LEFT);
    }
}
