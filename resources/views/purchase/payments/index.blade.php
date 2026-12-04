@extends('layouts.app')
@section('title','Pembayaran Pembelian')
@section('page-title','Pembayaran Pembelian')

{{-- Menampilkan tagihan PO yang belum lunas dan riwayat pembayaran ke supplier. --}}
@section('content')
@php
    $statusLabels = \App\Models\PurchaseOrder::PAYMENT_STATUS_LABELS;
    $statusColors = \App\Models\PurchaseOrder::PAYMENT_STATUS_COLORS;
    $canPay = auth()->user()->canAccessRoute('purchase.payments.create');
    $canCancel = auth()->user()->canAccessRoute('purchase.payments.cancel');
@endphp
<div class="procurement-heading d-flex flex-wrap justify-content-between align-items-center gap-3 mb-3">
    <div class="d-flex align-items-center gap-3">
        <div class="heading-icon"><i class="bi bi-credit-card"></i></div>
        <div>
            <h5 class="fw-bold mb-1">Pembayaran Pembelian</h5>
            <div class="small text-white-50">Pantau tagihan PO ke supplier dan catat pembayarannya, sekaligus atau dicicil</div>
        </div>
    </div>
</div>

<div class="row g-3 mb-3">
    <div class="col-12 col-md-4">
        <div class="card procurement-stat h-100" style="--accent:#dc3545">
            <div class="card-body">
                <div class="text-muted small">Total Belum Lunas</div>
                <div class="fw-bold fs-5 text-danger">Rp {{ number_format($summary['outstanding'],0,',','.') }}</div>
                <div class="small text-muted">Sisa tagihan seluruh PO ke supplier</div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-4">
        <div class="card procurement-stat h-100" style="--accent:#fd7e14">
            <div class="card-body">
                <div class="text-muted small">PO Belum Lunas</div>
                <div class="fw-bold fs-5 text-warning">{{ $summary['unpaid_count'] }}</div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-4">
        <div class="card procurement-stat h-100" style="--accent:#198754">
            <div class="card-body">
                <div class="text-muted small">Dibayar Bulan Ini</div>
                <div class="fw-bold fs-5 text-success">Rp {{ number_format($summary['paid_this_month'],0,',','.') }}</div>
            </div>
        </div>
    </div>
</div>

<ul class="nav nav-tabs mb-3">
    <li class="nav-item"><a class="nav-link {{ $tab==='bills'?'active fw-semibold':'' }}" href="{{ route('purchase.payments.index',['tab'=>'bills']) }}"><i class="bi bi-receipt me-1"></i>Tagihan Belum Lunas <span class="badge bg-light text-secondary ms-1">{{ $summary['unpaid_count'] }}</span></a></li>
    <li class="nav-item"><a class="nav-link {{ $tab==='history'?'active fw-semibold':'' }}" href="{{ route('purchase.payments.index',['tab'=>'history']) }}"><i class="bi bi-clock-history me-1"></i>Riwayat Pembayaran</a></li>
</ul>

<div class="procurement-filter mb-3">
    <form class="app-unified-filter d-flex flex-wrap gap-2 align-items-end" method="GET">
        <input type="hidden" name="tab" value="{{ $tab }}">
        <div>
            <label for="paymentSearch">{{ $tab==='bills' ? 'No. PO' : 'No. Pembayaran / PO' }}</label>
            <input id="paymentSearch" type="search" name="q" class="form-control form-control-sm" style="width:200px" value="{{ $filters['q'] ?? '' }}" placeholder="Cari nomor...">
        </div>
        <div>
            <label for="paymentSupplier">Supplier</label>
            <select id="paymentSupplier" name="supplier_id" class="form-select form-select-sm" style="width:200px">
                <option value="">Semua Supplier</option>
                @foreach($suppliers as $supplier)
                <option value="{{ $supplier->id }}" @selected(($filters['supplier_id'] ?? '')==$supplier->id)>{{ $supplier->name }}</option>
                @endforeach
            </select>
        </div>
        @if($tab==='history')
        <div>
            <label for="paymentStatus">Status</label>
            <select id="paymentStatus" name="status" class="form-select form-select-sm" style="width:160px">
                <option value="">Semua</option>
                <option value="active" @selected(($filters['status'] ?? '')==='active')>Berlaku</option>
                <option value="void" @selected(($filters['status'] ?? '')==='void')>Dibatalkan</option>
            </select>
        </div>
        <div>
            <label>Dari Tanggal</label>
            <input type="date" name="from" class="form-control form-control-sm" value="{{ $from }}">
        </div>
        <div>
            <label>Sampai Tanggal</label>
            <input type="date" name="to" class="form-control form-control-sm" value="{{ $to }}">
        </div>
        @endif
        <button class="btn btn-sm btn-primary px-3"><i class="bi bi-funnel me-1"></i>Terapkan</button>
        <a href="{{ route('purchase.payments.index',['tab'=>$tab]) }}" class="btn btn-sm btn-outline-secondary"><i class="bi bi-arrow-counterclockwise me-1" aria-hidden="true"></i>Reset</a>
    </form>
</div>

@if($tab==='bills')
<div class="card table-card">
    <div class="card-header bg-white border-0 py-3 d-flex flex-wrap justify-content-between gap-2">
        <div>
            <h6 class="fw-bold mb-1">Tagihan Belum Lunas</h6>
            <small class="text-muted">{{ $records->total() }} PO, diurutkan dari tanggal PO paling lama</small>
        </div>
        <div class="text-end"><div class="small text-muted">Sisa tagihan sesuai filter</div><div class="fw-bold text-danger">Rp {{ number_format($filteredOutstanding,0,',','.') }}</div></div>
    </div>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead>
                <tr>
                    <th>No. PO</th>
                    <th>Supplier</th>
                    <th>Tanggal PO</th>
                    <th class="text-end">Total Tagihan</th>
                    <th class="text-end">Sudah Dibayar</th>
                    <th class="text-end">Sisa</th>
                    <th class="text-center">Status Bayar</th>
                    <th class="text-center">Aksi</th>
                </tr>
            </thead>
            <tbody>
                @forelse($records as $order)
                @php $paymentStatus = $order->paymentStatus(); @endphp
                <tr>
                    <td><a href="{{ route('purchase.orders.show',$order) }}" class="fw-semibold font-monospace text-decoration-none">{{ $order->po_number }}</a><div class="small text-muted">{{ $order->status_label }}</div></td>
                    <td>{{ $order->supplier->name ?? '-' }}</td>
                    <td>{{ $order->order_date?->format('d/m/Y') }}</td>
                    <td class="text-end">Rp {{ number_format($order->billAmount(),0,',','.') }}</td>
                    <td class="text-end text-success">Rp {{ number_format($order->paidAmount(),0,',','.') }}</td>
                    <td class="text-end fw-bold text-danger">Rp {{ number_format($order->outstandingAmount(),0,',','.') }}</td>
                    <td class="text-center"><span class="badge bg-{{ $statusColors[$paymentStatus] }}">{{ $statusLabels[$paymentStatus] }}</span></td>
                    <td class="text-center">
                        @if($canPay)
                        <a href="{{ route('purchase.payments.create',['purchase_order_id'=>$order->id]) }}" class="btn btn-sm btn-primary py-0"><i class="bi bi-cash-coin me-1"></i>Bayar</a>
                        @endif
                    </td>
                </tr>
                @empty
                <tr><td colspan="8" class="text-center text-muted py-5"><i class="bi bi-check2-circle fs-3 d-block mb-2 text-success"></i>Tidak ada tagihan yang belum lunas.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if($records->hasPages())<div class="card-footer bg-white">{{ $records->links() }}</div>@endif
</div>
@else
<div class="card table-card">
    <div class="card-header bg-white border-0 py-3">
        <h6 class="fw-bold mb-1">Riwayat Pembayaran</h6>
        <small class="text-muted">{{ $records->total() }} pembayaran ditemukan. Pembayaran yang dibatalkan tetap tampil sebagai riwayat.</small>
    </div>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead>
                <tr>
                    <th>Tanggal</th>
                    <th>No. Pembayaran</th>
                    <th>PO / Supplier</th>
                    <th>Metode</th>
                    <th class="text-end">Nominal</th>
                    <th>Dicatat Oleh</th>
                    <th class="text-center">Aksi</th>
                </tr>
            </thead>
            <tbody>
                @forelse($records as $payment)
                <tr class="{{ $payment->isVoided() ? 'text-muted' : '' }}">
                    <td>{{ $payment->payment_date->format('d/m/Y') }}</td>
                    <td>
                        <div class="font-monospace fw-semibold">{{ $payment->payment_number }}</div>
                        @if($payment->isVoided())<span class="badge bg-secondary">Dibatalkan</span><div class="small text-break">Alasan: {{ $payment->void_reason }}</div>@endif
                        @if($payment->notes)<div class="small text-muted text-break">{{ $payment->notes }}</div>@endif
                    </td>
                    <td><a href="{{ route('purchase.orders.show',$payment->purchaseOrder) }}" class="font-monospace text-decoration-none">{{ $payment->purchaseOrder->po_number }}</a><div class="small text-muted">{{ $payment->purchaseOrder->supplier->name ?? '-' }}</div></td>
                    <td>{{ $payment->method_label }}</td>
                    <td class="text-end fw-semibold {{ $payment->isVoided() ? 'text-decoration-line-through' : '' }}">Rp {{ number_format($payment->amount,0,',','.') }}</td>
                    <td class="small">{{ $payment->createdBy->name ?? '-' }}</td>
                    <td class="text-center text-nowrap">
                        @if($payment->proof_path)<a href="{{ route('purchase.payments.proof',$payment) }}" class="btn btn-sm btn-outline-primary py-0" title="Unduh bukti pembayaran"><i class="bi bi-paperclip"></i></a>@endif
                        @if(!$payment->isVoided() && $canCancel)
                        <button type="button" class="btn btn-sm btn-outline-danger py-0 js-cancel-payment" data-action="{{ route('purchase.payments.cancel',$payment) }}" data-number="{{ $payment->payment_number }}" title="Batalkan pembayaran"><i class="bi bi-x-circle"></i></button>
                        @endif
                    </td>
                </tr>
                @empty
                <tr><td colspan="7" class="text-center text-muted py-5">Belum ada pembayaran pada periode ini.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if($records->hasPages())<div class="card-footer bg-white">{{ $records->links() }}</div>@endif
</div>
@if($canCancel)@include('purchase.payments.cancel-modal')@endif
@endif
@endsection
