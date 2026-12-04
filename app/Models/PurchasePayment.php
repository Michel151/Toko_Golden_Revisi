<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;

class PurchasePayment extends Model
{
    protected $fillable = [
        'payment_number', 'submission_token', 'purchase_order_id', 'payment_date', 'amount',
        'payment_method', 'proof_path', 'notes', 'created_by', 'voided_at', 'voided_by', 'void_reason',
    ];

    protected $casts = ['payment_date' => 'date', 'amount' => 'decimal:2', 'voided_at' => 'datetime'];

    public const METHODS = ['cash' => 'Tunai', 'transfer' => 'Transfer'];

    // Membuat nomor pembayaran berdasarkan bulan dan urutan terakhir, misalnya BY/2026/12/000001.
    public static function generatePaymentNumber(?\DateTimeInterface $issuedAt = null): string
    {
        $date = $issuedAt ? Carbon::instance($issuedAt)->setTimezone('Asia/Jakarta') : now('Asia/Jakarta');
        $prefix = 'BY/'.$date->format('Y/m').'/';
        $last = static::where('payment_number', 'like', "{$prefix}%")
            ->selectRaw('MAX(CAST(SUBSTR(payment_number, 12) AS DECIMAL(20,0))) AS sequence')->value('sequence');

        return $prefix.str_pad((int) $last + 1, 6, '0', STR_PAD_LEFT);
    }

    // Hanya pembayaran yang tidak dibatalkan yang dihitung sebagai pelunasan.
    public function scopeActive($query)
    {
        return $query->whereNull('voided_at');
    }

    // Memeriksa apakah pembayaran ini sudah dibatalkan.
    public function isVoided(): bool
    {
        return $this->voided_at !== null;
    }

    // Mengubah kode metode menjadi teks yang ditampilkan kepada pengguna.
    public function getMethodLabelAttribute(): string
    {
        return self::METHODS[$this->payment_method] ?? $this->payment_method;
    }

    // Mengambil PO yang dibayar.
    public function purchaseOrder() { return $this->belongsTo(PurchaseOrder::class); }
    // Mengambil pengguna yang mencatat pembayaran.
    public function createdBy() { return $this->belongsTo(User::class, 'created_by'); }
    // Mengambil pengguna yang membatalkan pembayaran.
    public function voidedBy() { return $this->belongsTo(User::class, 'voided_by'); }
}
