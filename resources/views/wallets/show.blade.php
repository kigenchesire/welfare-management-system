@extends('layouts.app')
@section('title', 'Wallet: '.$member->full_name)
@section('subtitle', $member->member_no.' · '.$member->phone)

@section('actions')
    <a href="{{ route('members.show', $member) }}" class="btn btn-outline-secondary">Member profile</a>
    @can('deposits.record')<a href="{{ route('payments.create', ['member_id' => $member->id]) }}" class="btn btn-primary">Record deposit</a>@endcan
@endsection

@section('content')
<div class="row g-3 mb-3">
    <div class="col-6 col-lg-3">@include('partials.stat', ['label' => 'Wallet balance', 'value' => money($member->balance), 'class' => $member->balance < 0 ? 'text-danger' : 'text-brand'])</div>
    <div class="col-6 col-lg-3">@include('partials.stat', ['label' => 'Opening balance', 'value' => money($opening), 'class' => $opening < 0 ? 'text-danger' : '', 'hint' => $opening < 0 ? 'Owed when the member was brought in' : 'Balance brought forward'])</div>
    <div class="col-6 col-lg-3">@include('partials.stat', ['label' => 'Outstanding invoices', 'value' => money($outstanding), 'class' => $outstanding > 0 ? 'text-danger' : ''])</div>
    <div class="col-6 col-lg-3">@include('partials.stat', ['label' => 'Net position', 'value' => money($member->balance - $outstanding)])</div>
</div>

@can('adjustments.manage')
<div class="card mb-3">
    <div class="card-header">
        <a class="text-reset text-decoration-none" data-bs-toggle="collapse" href="#openingForm">Edit opening balance <i class="bi bi-chevron-down small"></i></a>
    </div>
    <div class="collapse {{ $errors->has('opening_balance') || old('opening_balance') !== null ? 'show' : '' }}" id="openingForm">
        <div class="card-body">
            <p class="small text-muted mb-3">
                Enter the correct opening balance. Use a minus sign if the member owed money (e.g. <strong>-600</strong>).
                The difference is added to the ledger as an "Opening balance" entry, so the current balance moves by the same amount and the history stays complete.
            </p>
            <form method="POST" action="{{ route('wallets.opening', $member) }}" class="row g-2 align-items-start" id="openingBalanceForm"
                  data-confirm="Change this member's opening balance?">
                @csrf @method('PUT') @include('partials.submission')
                <div class="col-md-3">
                    <label class="form-label small" for="opening_balance">Opening balance ({{ $s['currency'] }})</label>
                    <input type="number" step="0.01" name="opening_balance" id="opening_balance" class="form-control @error('opening_balance') is-invalid @enderror"
                           value="{{ old('opening_balance', number_format($opening, 2, '.', '')) }}" data-current-opening="{{ $opening }}" data-current-balance="{{ $member->balance }}" required>
                </div>
                <div class="col-md-6">
                    <label class="form-label small" for="opening_reason">Reason</label>
                    <input type="text" name="reason" id="opening_reason" class="form-control @error('reason') is-invalid @enderror" value="{{ old('reason') }}" maxlength="200" required
                           placeholder="e.g. Corrected figure from the October balances list">
                </div>
                <div class="col-md-3">
                    <label class="form-label small d-none d-md-block">&nbsp;</label>
                    <button class="btn btn-primary w-100">Save opening balance</button>
                </div>
                <div class="col-12"><div class="form-text" id="openingPreview"></div></div>
            </form>
        </div>
    </div>
</div>
@push('scripts')
<script>
(function () {
    var input = document.getElementById('opening_balance'), out = document.getElementById('openingPreview');
    if (!input) return;
    var cur = @json($s['currency']);
    var fmt = function (n) { return (n < 0 ? '-' : '') + cur + ' ' + Math.abs(n).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 }); };
    var show = function () {
        var v = parseFloat(input.value);
        if (isNaN(v)) { out.textContent = ''; return; }
        var opening = parseFloat(input.dataset.currentOpening), balance = parseFloat(input.dataset.currentBalance);
        var diff = Math.round((v - opening) * 100) / 100;
        out.textContent = diff === 0 ? 'No change.' :
            'Opening balance ' + fmt(opening) + ' \u2192 ' + fmt(v) + '. Current wallet balance ' + fmt(balance) + ' \u2192 ' + fmt(balance + diff) + '.';
    };
    input.addEventListener('input', show);
    show();
})();
</script>
@endpush
@endcan

@can('adjustments.manage')
<div class="card mb-3">
    <div class="card-header">
        <a class="text-reset text-decoration-none" data-bs-toggle="collapse" href="#adjustForm">Post an adjustment <i class="bi bi-chevron-down small"></i></a>
    </div>
    <div class="collapse" id="adjustForm">
        <div class="card-body">
            <p class="small text-muted">Adjustments correct mistakes without deleting history. They appear in the ledger and audit log.</p>
            <form method="POST" action="{{ route('wallets.adjust', $member) }}" class="row g-2" data-confirm="Post this adjustment to the member's wallet?">
                @csrf @include('partials.submission')
                <div class="col-md-2">
                    <select name="direction" class="form-select">
                        <option value="credit">Credit (+)</option>
                        <option value="debit">Debit (-)</option>
                    </select>
                </div>
                <div class="col-md-2"><input type="number" step="0.01" min="0.01" name="amount" class="form-control" placeholder="Amount" required></div>
                <div class="col-md-5"><input type="text" name="reason" class="form-control" placeholder="Reason" required maxlength="250"></div>
                <div class="col-md-3"><button class="btn btn-primary w-100">Post adjustment</button></div>
                <div class="col-12">
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" name="authorize_negative" value="1" id="authNeg">
                        <label class="form-check-label small" for="authNeg">Authorise a negative balance if the debit exceeds the available balance</label>
                    </div>
                </div>
            </form>
        </div>
    </div>
</div>
@endcan

<div class="card">
    <div class="card-header d-flex justify-content-between">Ledger <button onclick="window.print()" class="btn btn-sm btn-light no-print">Print</button></div>
    @include('wallets._ledger', ['transactions' => $transactions, 'showMember' => false])
</div>
@endsection
