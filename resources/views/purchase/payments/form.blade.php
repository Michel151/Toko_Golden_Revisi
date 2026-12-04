@extends('layouts.app')
@section('title','Catat Pembayaran')
@section('page-title','Catat Pembayaran Pembelian')

{{-- Form pembayaran untuk satu PO; nominal awal diisi sisa tagihan agar pelunasan cukup sekali klik. --}}
@section('content')
@php
    $bill = $order->billAmount();
    $paid = $order->paidAmount();
    $outstanding = $order->outstandingAmount();
    $fallback = $from === 'order' ? route('purchase.orders.show',$order) : route('purchase.payments.index');
@endphp
<div class="mb-3"><x-back-link :fallback="$fallback" /></div>
<div class="procurement-heading mb-3"><div class="d-flex flex-wrap justify-content-between align-items-center gap-3"><div class="d-flex gap-3 align-items-center"><div class="heading-icon"><i class="bi bi-cash-coin"></i></div><div><div class="small text-white-50">Pembayaran untuk</div><h4 class="fw-bold mb-1 font-monospace">{{ $order->po_number }}</h4><div class="small text-white-50">{{ $order->supplier->name }}</div></div></div><div class="text-end"><div class="small text-white-50">Sisa Tagihan</div><div class="fs-5 fw-bold">Rp {{ number_format($outstanding,0,',','.') }}</div></div></div></div>

<div class="row g-3">
    <div class="col-lg-8">
        <form method="POST" action="{{ route('purchase.payments.store') }}" enctype="multipart/form-data" class="card table-card" id="paymentForm">
            @csrf
            <input type="hidden" name="submission_token" value="{{ $token }}">
            <input type="hidden" name="purchase_order_id" value="{{ $order->id }}">
            <input type="hidden" name="from" value="{{ $from }}">
            <div class="card-header bg-white border-0 pt-3"><h6 class="fw-bold mb-0"><i class="bi bi-pencil-square me-2"></i>Data Pembayaran</h6></div>
            <div class="card-body">
                <div class="row g-3">
                    <div class="col-md-6">
                        <label for="paymentDate" class="form-label fw-semibold">Tanggal Bayar <span class="text-danger">*</span></label>
                        <input id="paymentDate" type="date" name="payment_date" class="form-control @error('payment_date') is-invalid @enderror" value="{{ old('payment_date', now('Asia/Jakarta')->toDateString()) }}" min="{{ $order->order_date->toDateString() }}" max="{{ now('Asia/Jakarta')->toDateString() }}" required>
                        @error('payment_date')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-md-6">
                        <label for="paymentAmount" class="form-label fw-semibold">Nominal <span class="text-danger">*</span></label>
                        <div class="input-group">
                            <span class="input-group-text">Rp</span>
                            <input id="paymentAmount" type="text" name="amount" class="form-control js-decimal-currency @error('amount') is-invalid @enderror" value="{{ old('amount', $outstanding) }}" inputmode="decimal" min="0.01" max="{{ $outstanding }}" required>
                            <button type="button" class="btn btn-outline-success" id="payInFull" title="Isi dengan seluruh sisa tagihan">Lunasi</button>
                            @error('amount')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                        <div class="form-text">Isi lebih kecil dari sisa tagihan jika pembayaran dicicil.</div>
                    </div>
                    <div class="col-md-6">
                        <span class="form-label fw-semibold d-block">Metode Pembayaran <span class="text-danger">*</span></span>
                        @foreach(\App\Models\PurchasePayment::METHODS as $method => $label)
                        <div class="form-check form-check-inline">
                            <input class="form-check-input" type="radio" name="payment_method" id="method{{ $method }}" value="{{ $method }}" @checked(old('payment_method','transfer')===$method) required>
                            <label class="form-check-label" for="method{{ $method }}">{{ $label }}</label>
                        </div>
                        @endforeach
                        @error('payment_method')<div class="text-danger small">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-md-6">
                        <label for="paymentProof" class="form-label fw-semibold">Bukti Pembayaran</label>
                        <input id="paymentProof" type="file" name="proof" class="form-control @error('proof') is-invalid @enderror" accept=".pdf,.jpg,.jpeg,.png">
                        <div class="form-text">Opsional. PDF/JPG/PNG, maksimal 5 MB.</div>
                        @error('proof')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-12">
                        <label for="paymentNotes" class="form-label fw-semibold">Catatan</label>
                        <textarea id="paymentNotes" name="notes" class="form-control @error('notes') is-invalid @enderror" rows="2" maxlength="1000" placeholder="Misalnya: transfer BCA a.n. supplier, cicilan ke-2">{{ old('notes') }}</textarea>
                        @error('notes')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                </div>
            </div>
            <div class="card-footer bg-white d-flex flex-wrap gap-2">
                <button class="btn btn-primary"><i class="bi bi-save me-1"></i>Simpan Pembayaran</button>
                <x-back-link :fallback="$fallback" label="Batal" :small="false" />
            </div>
        </form>
    </div>
    <div class="col-lg-4">
        <div class="card table-card mb-3">
            <div class="card-header bg-white border-0 pt-3"><h6 class="fw-bold mb-0">Ringkasan Tagihan</h6></div>
            <div class="card-body">
                <div class="d-flex justify-content-between py-2 border-bottom"><span class="text-muted">Total Tagihan</span><span class="fw-semibold">Rp {{ number_format($bill,0,',','.') }}</span></div>
                <div class="d-flex justify-content-between py-2 border-bottom"><span class="text-muted">Sudah Dibayar</span><span class="text-success">Rp {{ number_format($paid,0,',','.') }}</span></div>
                <div class="d-flex justify-content-between py-2"><span class="text-muted">Sisa</span><span class="fw-bold text-danger">Rp {{ number_format($outstanding,0,',','.') }}</span></div>
                @if($order->status === 'closed')<div class="small text-muted mt-2">Sisa pesanan PO ini ditutup, jadi tagihan hanya untuk barang yang sudah diterima.</div>@endif
            </div>
        </div>
        @if($order->payments->isNotEmpty())
        <div class="card table-card">
            <div class="card-header bg-white border-0 pt-3"><h6 class="fw-bold mb-0">Pembayaran Sebelumnya</h6></div>
            <ul class="list-group list-group-flush">
                @foreach($order->payments as $payment)
                <li class="list-group-item d-flex justify-content-between {{ $payment->isVoided() ? 'text-muted' : '' }}">
                    <span>{{ $payment->payment_date->format('d/m/Y') }} · {{ $payment->method_label }}@if($payment->isVoided()) <span class="badge bg-secondary">Dibatalkan</span>@endif</span>
                    <span class="{{ $payment->isVoided() ? 'text-decoration-line-through' : 'fw-semibold' }}">Rp {{ number_format($payment->amount,0,',','.') }}</span>
                </li>
                @endforeach
            </ul>
        </div>
        @endif
    </div>
</div>
@push('scripts')
<script>
document.getElementById('payInFull').addEventListener('click', () => {
    const input = document.getElementById('paymentAmount');
    input.value = formatDecimalCurrencyValue({{ Js::from(number_format($outstanding, 2, '.', '')) }});
    input.dispatchEvent(new Event('input'));
});
</script>
@endpush
@endsection
