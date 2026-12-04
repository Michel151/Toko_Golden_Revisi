@extends('layouts.app')
@section('title',$order->po_number)
@section('page-title','Detail Purchase Order')
@section('content')
{{-- Menyiapkan teks status, warna, dan rata-rata persentase pemenuhan barang. --}}
@php $colors=\App\Models\PurchaseOrder::STATUS_COLORS;$labels=\App\Models\PurchaseOrder::STATUS_LABELS;$progress=$order->items->count()?round($order->items->avg(fn($item)=>(float)$item->quantity_ordered>0?min(100,((float)$item->quantity_received/(float)$item->quantity_ordered)*100):0)):0; @endphp
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <x-back-link :fallback="route('purchase.orders.index')" />
    <div class="d-flex flex-wrap gap-2">
        <a href="{{ route('purchase.orders.pdf',$order) }}" class="btn btn-sm btn-outline-danger" target="_blank"><i class="bi bi-file-pdf me-1"></i>PDF</a>
        <a href="{{ route('purchase.orders.excel',$order) }}" class="btn btn-sm btn-outline-success"><i class="bi bi-file-earmark-excel me-1"></i>Excel</a>
        @if($order->canModify() && auth()->user()->canAccessRoute('purchase.orders.edit'))
        <a href="{{ route('purchase.orders.edit',$order) }}" class="btn btn-sm btn-outline-warning"><i class="bi bi-pencil me-1"></i>Ubah Draf</a>
        @endif
        @if(in_array($order->status,['pending','partial']) && $order->items->contains(fn($item) => $item->receivableQuantity() > 0) && auth()->user()->canAccessRoute('purchase.receipts.create'))
        <a href="{{ route('purchase.receipts.create',['order_id'=>$order->id]) }}" class="btn btn-sm btn-success"><i class="bi bi-box-arrow-in-down me-1"></i>Terima Barang</a>
        @endif
    </div>
</div>
<div class="procurement-heading mb-3"><div class="d-flex flex-wrap justify-content-between align-items-center gap-3"><div class="d-flex gap-3 align-items-center"><div class="heading-icon"><i class="bi bi-file-earmark-text"></i></div><div><div class="small text-white-50">Purchase Order</div><h4 class="fw-bold mb-1 font-monospace">{{ $order->po_number }}</h4><div class="small text-white-50">{{ $order->supplier->name }}</div></div></div><div class="text-end"><span class="badge bg-{{ $colors[$order->status] }} mb-2">{{ $labels[$order->status] }}</span><div class="small text-white-50">Total Nilai</div><div class="fs-5 fw-bold">Rp {{ number_format($order->totalValue(),0,',','.') }}</div></div></div></div>
<div class="row g-3 mb-3">
    <div class="col-lg-4">
        <div class="card table-card h-100">
            <div class="card-header bg-white border-0 pt-3">
                <h6 class="fw-bold mb-0">Informasi PO</h6>
            </div>
            <div class="card-body">
                <div class="d-flex justify-content-between py-2 border-bottom">
                    <span class="text-muted">Supplier</span>
                    <span class="fw-semibold text-end">{{ $order->supplier->name }}</span>
                </div>
                <div class="d-flex justify-content-between py-2 border-bottom">
                    <span class="text-muted">Tanggal</span>
                    <span>{{ $order->order_date?->format('d/m/Y')??'-' }}</span>
                </div>
                <div class="d-flex justify-content-between py-2">
                    <span class="text-muted">Dibuat Oleh</span>
                    <span>{{ $order->createdBy->name??'-' }}</span>
                </div>
            </div>
        </div>
    </div>
    <div class="col-lg-8">
        <div class="card table-card h-100">
            <div class="card-header bg-white border-0 pt-3 d-flex justify-content-between">
                <div>
                    <h6 class="fw-bold mb-1">Progres Penerimaan</h6>
                    <small class="text-muted">Rata-rata penyelesaian seluruh item</small>
                </div>
                <span class="fs-5 fw-bold text-{{ $colors[$order->status] }}">{{ $progress }}%</span>
            </div>
            <div class="card-body">
                <div class="progress mb-3" style="height:10px">
                    <div class="progress-bar bg-{{ $colors[$order->status] }}" style="width:{{ $progress }}%"></div>
                </div>
                <div class="row text-center">
                    <div class="col">
                        <div class="text-muted small">Jumlah Item</div>
                        <div class="fw-bold">{{ $order->items->count() }}</div>
                    </div>
                    <div class="col">
                        <div class="text-muted small">Selesai</div>
                        <div class="fw-bold text-success">
                            {{ $order->items->filter(fn($item)=>$item->remainingQuantity()<=0)->count() }}
                        </div>
                    </div>
                    <div class="col">
                        <div class="text-muted small">Belum Selesai</div>
                        <div class="fw-bold text-warning">
                            {{ $order->items->filter(fn($item)=>$item->remainingQuantity()>0)->count() }}
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
<div class="card table-card mb-3">
    <div class="card-header bg-white border-0 py-3">
        <h6 class="fw-bold mb-1">Daftar Barang</h6>
        <small class="text-muted">Perbandingan jumlah dipesan dan diterima</small>
    </div>
    <div class="table-responsive">
        <table class="table table-hover procurement-table mb-0">
            <thead>
                <tr>
                    <th>Barang</th>
                    <th class="text-end">Dipesan</th>
                    <th class="text-end">Diterima</th>
                    <th class="text-end">Sisa</th>
                    <th>Progres</th>
                    <th class="text-end">Harga</th>
                    <th class="text-end">Subtotal</th>
                </tr>
            </thead>
            <tbody>
                {{-- Menampilkan jumlah pesanan, barang baik yang diterima, dan sisa pemenuhannya. --}}
                @foreach($order->items as $item)
                @php
                    $itemProgress = (float)$item->quantity_ordered > 0
                        ? min(100, ((float)$item->quantity_received / (float)$item->quantity_ordered) * 100)
                        : 0;
                    $unitName = $item->productUnit->unit->name??$item->product->buyUnit->name;
                @endphp
                <tr>
                    <td>
                        <div class="fw-semibold">{{ $item->product->name }}</div>
                        <small class="text-muted">{{ $unitName }}</small>
                    </td>
                    <td class="text-end">
                        {{ \App\Support\DisplayNumber::quantity($item->quantity_ordered) }} {{ $unitName }}
                    </td>
                    <td class="text-end fw-semibold text-success">
                        {{ \App\Support\DisplayNumber::quantity($item->quantity_received) }} {{ $unitName }}
                    </td>
                    <td class="text-end {{ $item->remainingQuantity()>0?'text-warning fw-semibold':'text-muted' }}">
                        {{ \App\Support\DisplayNumber::quantity($item->remainingQuantity()) }} {{ $unitName }}
                    </td>
                    <td style="min-width:120px">
                        <div class="progress" style="height:6px">
                            <div class="progress-bar bg-{{ $itemProgress>=100?'success':'info' }}"
                                style="width:{{ $itemProgress }}%"></div>
                        </div>
                        <small class="text-muted">{{ round($itemProgress) }}%</small>
                    </td>
                    <td class="text-end">Rp {{ number_format($item->buy_price,0,',','.') }}</td>
                    <td class="text-end fw-semibold">
                        Rp {{ number_format($order->root_purchase_order_id ? 0 : $item->quantity_ordered*$item->buy_price,0,',','.') }}
                    </td>
                </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>
{{-- Menampilkan dokumen penerimaan yang telah dicatat untuk PO ini. --}}
@if($order->receipts->count())
<div class="card table-card">
    <div class="card-header bg-white border-0 py-3">
        <h6 class="fw-bold mb-1">
            <i class="bi bi-clock-history me-2 text-primary"></i>Riwayat Penerimaan
        </h6>
        <small class="text-muted">{{ $order->receipts->count() }} kali penerimaan</small>
    </div>
    <div class="table-responsive">
        <table class="table table-hover mb-0">
            <thead>
                <tr>
                    <th>Tanggal</th>
                    <th>Jumlah Alokasi</th>
                    <th>Diterima Oleh</th>
                    <th class="text-end">Aksi</th>
                </tr>
            </thead>
            <tbody>
                @foreach($order->receipts as $receipt)
                <tr>
                    <td>{{ $receipt->receipt_date?->format('d/m/Y')??'-' }}</td>
                    <td>{{ $receipt->items->count() }} alokasi</td>
                    <td>{{ $receipt->receivedBy->name??'-' }}</td>
                    <td class="text-end">
                        @if(auth()->user()->canAccessRoute('purchase.receipts.show'))
                        <a href="{{ route('purchase.receipts.show',$receipt) }}" class="btn btn-sm btn-outline-primary py-0">
                            <i class="bi bi-eye me-1"></i>Detail
                        </a>
                        @endif
                    </td>
                </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>
@endif
{{-- Menampilkan tagihan PO, pembayaran yang sudah dicatat, dan sisa yang belum dibayar. --}}
@if(auth()->user()->canAccessRoute('purchase.payments.index') && $order->billAmount() > 0)
@php
    $paymentStatus = $order->paymentStatus();
    $canCancelPayment = auth()->user()->canAccessRoute('purchase.payments.cancel');
@endphp
<div class="card table-card mt-3" id="po-payments">
    <div class="card-header bg-white border-0 py-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
        <div>
            <h6 class="fw-bold mb-1"><i class="bi bi-credit-card me-2 text-primary"></i>Pembayaran <span class="badge bg-{{ \App\Models\PurchaseOrder::PAYMENT_STATUS_COLORS[$paymentStatus] }} ms-1">{{ \App\Models\PurchaseOrder::PAYMENT_STATUS_LABELS[$paymentStatus] }}</span></h6>
            <small class="text-muted">{{ $order->status === 'closed' ? 'Sisa pesanan ditutup, jadi tagihan hanya untuk barang yang sudah diterima.' : 'Tagihan mengikuti nilai PO yang sudah dikonfirmasi.' }}</small>
        </div>
        @if($order->canReceivePayment() && auth()->user()->canAccessRoute('purchase.payments.create'))
        <a href="{{ route('purchase.payments.create',['purchase_order_id'=>$order->id,'from'=>'order']) }}" class="btn btn-sm btn-primary"><i class="bi bi-cash-coin me-1"></i>Catat Pembayaran</a>
        @endif
    </div>
    <div class="card-body pt-0">
        <div class="row text-center g-2">
            <div class="col"><div class="text-muted small">Total Tagihan</div><div class="fw-bold">Rp {{ number_format($order->billAmount(),0,',','.') }}</div></div>
            <div class="col"><div class="text-muted small">Sudah Dibayar</div><div class="fw-bold text-success">Rp {{ number_format($order->paidAmount(),0,',','.') }}</div></div>
            <div class="col"><div class="text-muted small">Sisa</div><div class="fw-bold {{ $order->outstandingAmount() > 0 ? 'text-danger' : 'text-success' }}">Rp {{ number_format($order->outstandingAmount(),0,',','.') }}</div></div>
        </div>
    </div>
    @if($order->payments->isNotEmpty())
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead><tr><th>Tanggal</th><th>No. Pembayaran</th><th>Metode</th><th class="text-end">Nominal</th><th>Dicatat Oleh</th><th class="text-end">Aksi</th></tr></thead>
            <tbody>
                @foreach($order->payments as $payment)
                <tr class="{{ $payment->isVoided() ? 'text-muted' : '' }}">
                    <td>{{ $payment->payment_date->format('d/m/Y') }}</td>
                    <td><span class="font-monospace">{{ $payment->payment_number }}</span>@if($payment->isVoided()) <span class="badge bg-secondary">Dibatalkan</span><div class="small text-break">Alasan: {{ $payment->void_reason }}</div>@endif @if($payment->notes)<div class="small text-muted text-break">{{ $payment->notes }}</div>@endif</td>
                    <td>{{ $payment->method_label }}</td>
                    <td class="text-end fw-semibold {{ $payment->isVoided() ? 'text-decoration-line-through' : '' }}">Rp {{ number_format($payment->amount,0,',','.') }}</td>
                    <td class="small">{{ $payment->createdBy->name ?? '-' }}</td>
                    <td class="text-end text-nowrap">
                        @if($payment->proof_path)<a href="{{ route('purchase.payments.proof',$payment) }}" class="btn btn-sm btn-outline-primary py-0" title="Unduh bukti pembayaran"><i class="bi bi-paperclip"></i></a>@endif
                        @if(!$payment->isVoided() && $canCancelPayment)
                        <button type="button" class="btn btn-sm btn-outline-danger py-0 js-cancel-payment" data-action="{{ route('purchase.payments.cancel',$payment) }}" data-number="{{ $payment->payment_number }}" title="Batalkan pembayaran"><i class="bi bi-x-circle"></i></button>
                        @endif
                    </td>
                </tr>
                @endforeach
            </tbody>
        </table>
    </div>
    @endif
</div>
@if($canCancelPayment)@include('purchase.payments.cancel-modal')@endif
@endif
<section class="bg-white p-3 mt-3 border-bottom">
<h6 class="fw-bold">Tindak Lanjut Penerimaan</h6>
{{-- Menampilkan PO asal, masalah yang belum selesai, dan pesanan penggantinya. --}}
@if($order->rootOrder)<div class="mb-2">PO Asal: <a href="{{ route('purchase.orders.show',$order->rootOrder) }}">{{ $order->rootOrder->po_number }}</a> <span class="badge bg-success">Tanpa tagihan tambahan</span></div>@endif
@foreach($order->items as $item)
@if($item->quantity_reserved>0)<div class="border-top py-2 d-flex flex-wrap justify-content-between gap-2"><span>{{ $item->product->name }}</span><span class="text-warning">{{ \App\Support\DisplayNumber::quantity($item->quantity_reserved) }} {{ $item->productUnit?->unit?->name }} menunggu penyelesaian masalah</span><span>Sisa penerimaan: {{ number_format($item->receivableQuantity(),4,',','.') }}</span></div>@endif
@endforeach
@foreach($order->replacementOrders as $replacement)<div class="border-top py-2 d-flex justify-content-between gap-2"><a href="{{ route('purchase.orders.show',$replacement) }}">{{ $replacement->po_number }}</a><span>{{ $replacement->status==='completed'?'Pemenuhan Selesai':'Menunggu Penerimaan' }}</span></div>@endforeach
</section>
@include('purchase.orders.lifecycle')
@endsection
