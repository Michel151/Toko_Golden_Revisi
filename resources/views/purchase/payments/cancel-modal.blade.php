{{-- Form pembatalan pembayaran bersama; tombol .js-cancel-payment mengisi tujuan dan nomor pembayaran. --}}
<div class="modal fade" id="cancelPaymentModal" tabindex="-1" aria-labelledby="cancelPaymentTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form method="POST" class="modal-content" id="cancelPaymentForm">
            @csrf
            <div class="modal-header">
                <h6 class="modal-title fw-bold" id="cancelPaymentTitle">Batalkan Pembayaran <span class="font-monospace" data-payment-number></span>?</h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
            </div>
            <div class="modal-body">
                <p class="small text-muted">Gunakan ini jika pembayaran salah input. Data tetap disimpan sebagai riwayat, tetapi tidak lagi dihitung sebagai pelunasan sehingga sisa tagihan PO bertambah kembali.</p>
                <label for="cancelPaymentReason" class="form-label small fw-semibold">Alasan Pembatalan <span class="text-danger">*</span></label>
                <textarea id="cancelPaymentReason" name="void_reason" class="form-control form-control-sm" rows="2" maxlength="500" required></textarea>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Kembali</button>
                <button class="btn btn-sm btn-danger"><i class="bi bi-x-circle me-1"></i>Ya, Batalkan Pembayaran</button>
            </div>
        </form>
    </div>
</div>
@push('scripts')
<script>
document.querySelectorAll('.js-cancel-payment').forEach(button => button.addEventListener('click', () => {
    const form = document.getElementById('cancelPaymentForm');
    form.action = button.dataset.action;
    form.querySelector('[data-payment-number]').textContent = button.dataset.number;
    form.querySelector('textarea').value = '';
    bootstrap.Modal.getOrCreateInstance(document.getElementById('cancelPaymentModal')).show();
}));
</script>
@endpush
