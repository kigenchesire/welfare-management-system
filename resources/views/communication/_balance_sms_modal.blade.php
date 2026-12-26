{{--
    "SMS by wallet balance" pop-up: one message to every active member whose wallet balance is
    below an amount, between two amounts or above an amount. The recipient count updates live.
--}}
@php
    $quota = \App\Services\SmsService::quota();
    $gatewayOn = app(\App\Services\SmsService::class)->gatewayReady();
    $reopen = old('_form') === 'balance_sms';
    $mode = old('mode', 'below');
    $currency = \App\Support\Settings::get('currency', 'KES');
@endphp
<div class="modal fade" id="balanceSmsModal" tabindex="-1" aria-labelledby="balanceSmsTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-lg modal-fullscreen-sm-down">
        <form method="POST" action="{{ route('sms.balance.send') }}" class="modal-content" id="balanceSmsForm">
            @csrf
            <input type="hidden" name="_form" value="balance_sms">

            <div class="modal-header">
                <h5 class="modal-title" id="balanceSmsTitle">SMS members by wallet balance</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>

            <div class="modal-body">
                @unless($gatewayOn)
                    <div class="alert alert-warning small mb-3">SMS sending is switched off (System Settings &rsaquo; SMS Gateway), so messages cannot be sent right now. You can still check who would receive them.</div>
                @endunless

                <label class="form-label">Send to active members whose wallet balance is</label>
                <div class="row g-2 align-items-end mb-2">
                    <div class="col-12 col-md-4">
                        <select name="mode" id="balMode" class="form-select">
                            <option value="below" @selected($mode === 'below')>Below</option>
                            <option value="between" @selected($mode === 'between')>Between</option>
                            <option value="above" @selected($mode === 'above')>Above</option>
                            <option value="all" @selected($mode === 'all')>Any amount (all active members)</option>
                        </select>
                    </div>
                    <div class="col-6 col-md-4" id="balMinWrap">
                        <div class="input-group">
                            <span class="input-group-text">{{ $currency }}</span>
                            <input type="number" step="0.01" name="min" id="balMin" class="form-control @error('min') is-invalid @enderror" value="{{ old('min') }}" placeholder="From" aria-label="Lower amount">
                        </div>
                    </div>
                    <div class="col-6 col-md-4" id="balMaxWrap">
                        <div class="input-group">
                            <span class="input-group-text">{{ $currency }}</span>
                            <input type="number" step="0.01" name="max" id="balMax" class="form-control @error('max') is-invalid @enderror" value="{{ old('max', '1050') }}" placeholder="To" aria-label="Upper amount">
                        </div>
                    </div>
                </div>
                @error('min')<div class="small text-danger">{{ $message }}</div>@enderror
                @error('max')<div class="small text-danger">{{ $message }}</div>@enderror
                <div class="form-text mb-3" id="balRule"></div>

                {{-- Live recipient count --}}
                <div class="border rounded p-3 mb-3 bg-light" id="balSummary" aria-live="polite">
                    <div class="d-flex flex-wrap gap-4">
                        <div><div class="small text-muted">Members matching</div><div class="fs-4 fw-bold" id="balMembers">-</div></div>
                        <div><div class="small text-muted">Will receive the SMS</div><div class="fs-4 fw-bold text-brand" id="balRecipients">-</div></div>
                        <div><div class="small text-muted">No mobile number</div><div class="fs-4 fw-bold" id="balNoPhone">-</div></div>
                        <div><div class="small text-muted">SMS needed</div><div class="fs-4 fw-bold" id="balSms">-</div></div>
                    </div>
                    <div class="small mt-2" id="balQuota">
                        @if($quota['limit'] > 0)
                            {{ number_format($quota['remaining']) }} of {{ number_format($quota['limit']) }} SMS left this year.
                        @else
                            No annual SMS limit set.
                        @endif
                    </div>
                    <button type="button" class="btn btn-link btn-sm px-0 mt-1" data-bs-toggle="collapse" data-bs-target="#balList" aria-expanded="false">Show the members</button>
                    <div class="collapse" id="balList">
                        <div class="table-responsive mt-2" style="max-height: 240px;">
                            <table class="table table-sm small mb-0">
                                <thead><tr><th>Member</th><th>Phone</th><th class="text-end">Balance</th></tr></thead>
                                <tbody id="balListBody"></tbody>
                            </table>
                        </div>
                    </div>
                </div>

                <div class="mb-1">
                    <label class="form-label" for="balMessage">Message</label>
                    <textarea name="message" id="balMessage" class="form-control @error('message') is-invalid @enderror" rows="4" maxlength="480" required>{{ old('message', 'Dear {first_name}, your welfare wallet balance is {balance}. ') }}</textarea>
                    @error('message')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="d-flex flex-wrap gap-1 mb-2">
                    <span class="small text-muted me-1">Insert:</span>
                    @foreach(['{first_name}' => 'First name', '{name}' => 'Full name', '{balance}' => 'Balance', '{member_no}' => 'Member no.'] as $tag => $label)
                        <button type="button" class="btn btn-outline-secondary btn-sm py-0" data-bal-tag="{{ $tag }}">{{ $label }}</button>
                    @endforeach
                </div>
                <div class="form-text">
                    Each member gets their own name and balance filled in. Every 160 characters counts as one SMS,
                    so a longer name or balance can make one member's message use an extra SMS. "SMS needed" counts this exactly.
                </div>
                <div class="small mt-2 d-none" id="balExampleWrap">
                    <span class="text-muted">Example:</span> <span id="balExample"></span>
                </div>
            </div>

            <div class="modal-footer">
                <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
                <button class="btn btn-primary" id="balSendBtn" disabled>
                    <i class="bi bi-send me-1"></i><span id="balSendLabel">Send</span>
                </button>
            </div>
        </form>
    </div>
</div>

@push('scripts')
<script>
(function () {
    var modal = document.getElementById('balanceSmsModal');
    if (!modal) return;
    var form = document.getElementById('balanceSmsForm'),
        mode = document.getElementById('balMode'),
        min = document.getElementById('balMin'),
        max = document.getElementById('balMax'),
        text = document.getElementById('balMessage'),
        sendBtn = document.getElementById('balSendBtn'),
        gatewayOn = @json($gatewayOn),
        previewUrl = @json(route('sms.balance.preview')),
        currency = @json($currency),
        timer, seq = 0, last = null;

    function $(id) { return document.getElementById(id); }
    function fmt(n) { return Number(n).toLocaleString(); }
    function amount(v) { return currency + ' ' + Number(v).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }

    // Show only the amount boxes the chosen option needs.
    function layout() {
        var m = mode.value;
        $('balMinWrap').classList.toggle('d-none', m === 'below' || m === 'all');
        $('balMaxWrap').classList.toggle('d-none', m === 'above' || m === 'all');
        min.placeholder = m === 'between' ? 'From' : 'Amount';
        max.placeholder = m === 'between' ? 'To' : 'Amount';
        var rule = {
            below: 'Less than the amount. Negative balances (members who owe) are included.',
            between: 'From the lower amount up to and including the upper amount.',
            above: 'More than the amount.',
            all: 'Every active member, whatever their balance.'
        };
        $('balRule').textContent = rule[m];
    }

    function setBusy() {
        ['balMembers', 'balRecipients', 'balNoPhone', 'balSms'].forEach(function (id) { $(id).textContent = '…'; });
    }

    function render(d) {
        last = d;
        $('balMembers').textContent = fmt(d.members);
        $('balRecipients').textContent = fmt(d.recipients);
        $('balNoPhone').textContent = fmt(d.no_phone);
        $('balNoPhone').classList.toggle('text-danger', d.no_phone > 0);
        $('balSms').textContent = fmt(d.sms);
        var over = d.remaining !== null && d.sms > d.remaining;
        $('balSms').classList.toggle('text-danger', over);
        $('balQuota').textContent = d.remaining === null ? 'No annual SMS limit set.'
            : (over ? 'Not enough SMS left: this needs ' + fmt(d.sms) + ' but only ' + fmt(d.remaining) + ' remain this year.'
                    : fmt(d.remaining) + ' SMS left this year; ' + fmt(d.remaining - d.sms) + ' will remain after sending.');
        $('balQuota').classList.toggle('text-danger', over);

        var body = $('balListBody');
        body.innerHTML = '';
        if (!d.list.length) {
            body.innerHTML = '<tr><td colspan="3" class="text-muted">No active members in this range.</td></tr>';
        }
        d.list.forEach(function (r) {
            var tr = document.createElement('tr');
            [r.name + (r.member_no ? ' (' + r.member_no + ')' : ''), r.phone || 'No mobile number', r.balance].forEach(function (v, i) {
                var td = document.createElement('td');
                td.textContent = v;
                if (i === 1 && !r.phone) td.className = 'text-danger';
                if (i === 2) td.className = 'text-end text-nowrap' + (r.negative ? ' text-danger' : '');
                tr.appendChild(td);
            });
            body.appendChild(tr);
        });
        if (d.members > d.list.length) {
            body.insertAdjacentHTML('beforeend', '<tr><td colspan="3" class="text-muted">… and ' + fmt(d.members - d.list.length) + ' more.</td></tr>');
        }

        $('balExampleWrap').classList.toggle('d-none', !d.example);
        $('balExample').textContent = d.example || '';

        $('balSendLabel').textContent = d.recipients ? 'Send to ' + fmt(d.recipients) + ' member' + (d.recipients === 1 ? '' : 's') : 'Send';
        sendBtn.disabled = !gatewayOn || !d.recipients || over || !text.value.trim();
        form.setAttribute('data-confirm', 'Send this SMS to ' + fmt(d.recipients) + ' member(s) with a wallet balance ' + d.range
            + '? It uses ' + fmt(d.sms) + ' SMS.');
    }

    function showError(msg) {
        last = null;
        ['balMembers', 'balRecipients', 'balNoPhone', 'balSms'].forEach(function (id) { $(id).textContent = '-'; });
        $('balQuota').textContent = msg;
        $('balQuota').classList.add('text-danger');
        $('balListBody').innerHTML = '';
        $('balExampleWrap').classList.add('d-none');
        $('balSendLabel').textContent = 'Send';
        sendBtn.disabled = true;
    }

    function refresh() {
        clearTimeout(timer);
        timer = setTimeout(function () {
            var m = mode.value;
            if ((m === 'below' || m === 'between') && max.value === '') return showError('Enter the ' + (m === 'between' ? 'upper ' : '') + 'amount.');
            if ((m === 'above' || m === 'between') && min.value === '') return showError('Enter the ' + (m === 'between' ? 'lower ' : '') + 'amount.');
            var params = new URLSearchParams({ mode: m, message: text.value });
            if (m !== 'below' && m !== 'all') params.set('min', min.value);
            if (m !== 'above' && m !== 'all') params.set('max', max.value);
            var mine = ++seq;
            setBusy();
            fetch(previewUrl + '?' + params.toString(), { headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' } })
                .then(function (r) { return r.json().then(function (j) { return { ok: r.ok, body: j }; }); })
                .then(function (res) {
                    if (mine !== seq) return; // a newer request is on its way
                    if (!res.ok) {
                        var errs = res.body.errors || {};
                        var first = Object.keys(errs).length ? errs[Object.keys(errs)[0]][0] : (res.body.message || 'Could not count the members.');
                        return showError(first);
                    }
                    render(res.body);
                })
                .catch(function () { if (mine === seq) showError('Could not count the members. Check your connection.'); });
        }, 300);
    }

    mode.addEventListener('change', function () { layout(); refresh(); });
    [min, max, text].forEach(function (el) { el.addEventListener('input', refresh); });

    // Insert a placeholder such as {first_name} at the cursor.
    modal.querySelectorAll('[data-bal-tag]').forEach(function (b) {
        b.addEventListener('click', function () {
            var tag = b.getAttribute('data-bal-tag'), s = text.selectionStart, e = text.selectionEnd;
            text.value = text.value.slice(0, s) + tag + text.value.slice(e);
            text.focus();
            text.setSelectionRange(s + tag.length, s + tag.length);
            refresh();
        });
    });

    form.addEventListener('submit', function (e) {
        // Only send what the count on screen shows.
        if (!last || !last.recipients || !text.value.trim()) { e.preventDefault(); refresh(); }
    });

    modal.addEventListener('shown.bs.modal', function () { (mode.value === 'above' ? min : (mode.value === 'all' ? text : max)).focus(); refresh(); });

    layout();
    @if($reopen)
        bootstrap.Modal.getOrCreateInstance(modal).show();
    @endif
})();
</script>
@endpush
