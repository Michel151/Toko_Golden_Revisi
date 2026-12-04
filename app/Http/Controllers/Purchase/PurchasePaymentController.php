<?php

namespace App\Http\Controllers\Purchase;

use App\Http\Controllers\Controller;
use App\Models\PurchaseOrder;
use App\Models\PurchasePayment;
use App\Models\Supplier;
use App\Services\AuditService;
use App\Support\MonthlyDateRange;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PurchasePaymentController extends Controller
{
    // Menampilkan tagihan PO yang belum lunas dan riwayat pembayaran ke supplier.
    public function index(Request $request)
    {
        $filters = $request->validate([
            'tab' => ['nullable', Rule::in(['bills', 'history'])],
            'supplier_id' => ['nullable', 'integer', 'exists:suppliers,id'],
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(['active', 'void'])],
        ]);
        $tab = $filters['tab'] ?? 'bills';
        $suppliers = Supplier::orderBy('name')->get(['id', 'name']);

        // Semua tagihan yang belum lunas, dipakai untuk ringkasan dan tab tagihan.
        $unpaidOrders = $this->payableOrders()->get()->filter(fn ($order) => $order->outstandingAmount() > 0);
        $summary = [
            'outstanding' => $unpaidOrders->sum(fn ($order) => $order->outstandingAmount()),
            'unpaid_count' => $unpaidOrders->count(),
            'paid_this_month' => (float) PurchasePayment::active()
                ->whereBetween('payment_date', [now('Asia/Jakarta')->startOfMonth()->toDateString(), now('Asia/Jakarta')->toDateString()])
                ->sum('amount'),
        ];

        $from = $to = null;
        if ($tab === 'bills') {
            $bills = $unpaidOrders
                ->when($filters['supplier_id'] ?? null, fn ($orders, $supplierId) => $orders->where('supplier_id', (int) $supplierId))
                ->when($filters['q'] ?? null, fn ($orders, $q) => $orders->filter(fn ($order) => str_contains(strtolower($order->po_number), strtolower($q))))
                ->sortBy([['order_date', 'asc'], ['id', 'asc']])->values();
            $page = LengthAwarePaginator::resolveCurrentPage();
            $records = new LengthAwarePaginator($bills->forPage($page, 25)->values(), $bills->count(), 25, $page,
                ['path' => $request->url(), 'query' => $request->query()]);
            $filteredOutstanding = $bills->sum(fn ($order) => $order->outstandingAmount());
        } else {
            ['from' => $from, 'to' => $to] = MonthlyDateRange::fromRequest($request);
            $records = PurchasePayment::with(['purchaseOrder.supplier', 'createdBy', 'voidedBy'])
                ->when($from, fn ($query) => $query->whereDate('payment_date', '>=', $from))
                ->when($to, fn ($query) => $query->whereDate('payment_date', '<=', $to))
                ->when($filters['supplier_id'] ?? null, fn ($query, $supplierId) => $query->whereHas('purchaseOrder', fn ($order) => $order->where('supplier_id', $supplierId)))
                ->when($filters['q'] ?? null, fn ($query, $q) => $query->where(fn ($search) => $search->where('payment_number', 'like', "%{$q}%")
                    ->orWhereHas('purchaseOrder', fn ($order) => $order->where('po_number', 'like', "%{$q}%"))))
                ->when(($filters['status'] ?? null) === 'active', fn ($query) => $query->whereNull('voided_at'))
                ->when(($filters['status'] ?? null) === 'void', fn ($query) => $query->whereNotNull('voided_at'))
                ->latest('payment_date')->latest('id')->paginate(25)->withQueryString();
            $filteredOutstanding = null;
        }

        return view('purchase.payments.index', compact('tab', 'filters', 'suppliers', 'summary', 'records', 'filteredOutstanding', 'from', 'to'));
    }

    // Membuka form pembayaran untuk satu PO yang masih memiliki sisa tagihan.
    public function create(Request $request)
    {
        $request->validate(['purchase_order_id' => ['required', 'integer', 'exists:purchase_orders,id'], 'from' => ['nullable', Rule::in(['order', 'payments'])]]);
        $order = PurchaseOrder::with(['supplier', 'items', 'payments' => fn ($query) => $query->latest('payment_date')->latest('id')])
            ->findOrFail($request->integer('purchase_order_id'));
        if (! $order->canReceivePayment()) {
            return back()->with('error', 'PO ini tidak memiliki sisa tagihan yang bisa dibayar.');
        }

        return view('purchase.payments.form', [
            'order' => $order, 'token' => (string) str()->uuid(), 'from' => $request->input('from', 'payments'),
        ]);
    }

    // Menyimpan pembayaran; nominal tidak boleh melebihi sisa tagihan PO.
    public function store(Request $request)
    {
        $data = $request->validate([
            'submission_token' => ['required', 'uuid'],
            'purchase_order_id' => ['required', 'integer', 'exists:purchase_orders,id'],
            'payment_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'amount' => ['required', 'numeric', 'regex:/^\d+(\.\d{1,2})?$/', 'min:0.01', 'max:9999999999999.99'],
            'payment_method' => ['required', Rule::in(array_keys(PurchasePayment::METHODS))],
            'proof' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:5120'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'from' => ['nullable', Rule::in(['order', 'payments'])],
        ], [], [
            'payment_date' => 'tanggal bayar', 'amount' => 'nominal', 'payment_method' => 'metode pembayaran',
            'proof' => 'bukti pembayaran', 'notes' => 'catatan',
        ]);
        $redirect = fn (PurchaseOrder $order) => ($data['from'] ?? 'payments') === 'order'
            ? redirect()->route('purchase.orders.show', $order)
            : redirect()->route('purchase.payments.index');

        // Form yang sama tidak boleh tersimpan dua kali (misalnya tombol simpan diklik dua kali).
        if ($existing = PurchasePayment::where('submission_token', $data['submission_token'])->first()) {
            return $redirect($existing->purchaseOrder);
        }
        $path = $request->hasFile('proof') ? $request->file('proof')->store('purchase-payment-proofs', 'local') : null;
        try {
            $payment = DB::transaction(function () use ($data, $path) {
                // Kunci PO agar dua pembayaran bersamaan tidak melebihi tagihan.
                $order = PurchaseOrder::whereKey($data['purchase_order_id'])->lockForUpdate()->firstOrFail();
                $order->load('items');
                if ($data['payment_date'] < $order->order_date->toDateString()) {
                    throw ValidationException::withMessages(['payment_date' => 'Tanggal bayar tidak boleh sebelum tanggal PO ('.$order->order_date->format('d/m/Y').').']);
                }
                $outstanding = $order->outstandingAmount();
                if ($outstanding <= 0) {
                    throw ValidationException::withMessages(['amount' => 'PO ini tidak memiliki sisa tagihan yang bisa dibayar.']);
                }
                if ((float) $data['amount'] > $outstanding + 0.005) {
                    throw ValidationException::withMessages(['amount' => 'Nominal melebihi sisa tagihan Rp '.number_format($outstanding, 2, ',', '.').'.']);
                }
                $payment = PurchasePayment::create([
                    'payment_number' => PurchasePayment::generatePaymentNumber(),
                    'submission_token' => $data['submission_token'],
                    'purchase_order_id' => $order->id,
                    'payment_date' => $data['payment_date'],
                    'amount' => $data['amount'],
                    'payment_method' => $data['payment_method'],
                    'proof_path' => $path,
                    'notes' => $data['notes'] ?? null,
                    'created_by' => auth()->id(),
                ]);
                AuditService::record('create', 'purchase_payment', 'Mencatat pembayaran '.$payment->payment_number.' untuk PO '.$order->po_number, $payment, null, $payment->toArray());

                return $payment;
            });
        } catch (\Throwable $error) {
            if ($path) Storage::disk('local')->delete($path);
            if ($existing = PurchasePayment::where('submission_token', $data['submission_token'])->first()) {
                return $redirect($existing->purchaseOrder);
            }
            throw $error;
        }
        $order = $payment->purchaseOrder->load('items');
        $message = 'Pembayaran '.$payment->payment_number.' dicatat. '
            .($order->paymentStatus() === 'paid' ? 'PO '.$order->po_number.' sudah lunas.' : 'Sisa tagihan Rp '.number_format($order->outstandingAmount(), 0, ',', '.').'.');

        return $redirect($order)->with('success', $message);
    }

    // Membatalkan pembayaran yang salah input; datanya tetap disimpan dan tidak dihitung lagi.
    public function cancel(Request $request, PurchasePayment $payment)
    {
        $data = $request->validate(['void_reason' => ['required', 'string', 'max:500']], [], ['void_reason' => 'alasan pembatalan']);
        DB::transaction(function () use ($payment, $data) {
            $row = PurchasePayment::whereKey($payment->id)->lockForUpdate()->firstOrFail();
            abort_if($row->isVoided(), 409, 'Pembayaran sudah dibatalkan.');
            $old = $row->toArray();
            $row->update(['voided_at' => now(), 'voided_by' => auth()->id(), 'void_reason' => $data['void_reason']]);
            AuditService::record('void', 'purchase_payment', 'Membatalkan pembayaran '.$row->payment_number, $row, $old, $row->toArray());
        });

        return back()->with('success', 'Pembayaran '.$payment->payment_number.' dibatalkan dan tidak dihitung sebagai pelunasan.');
    }

    // Mengunduh bukti pembayaran jika file masih tersedia.
    public function proof(PurchasePayment $payment)
    {
        abort_unless($payment->proof_path && Storage::disk('local')->exists($payment->proof_path), 404);

        return Storage::disk('local')->download($payment->proof_path);
    }

    // PO yang sudah menjadi tagihan beserta total pembayaran aktifnya.
    private function payableOrders()
    {
        return PurchaseOrder::with(['supplier', 'items'])
            ->whereNull('root_purchase_order_id')
            ->whereIn('status', PurchaseOrder::PAYABLE_STATUSES)
            ->withSum(['payments as paid_total' => fn ($query) => $query->whereNull('voided_at')], 'amount');
    }
}
