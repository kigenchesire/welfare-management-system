{{--
    "Send SMS" pop-up: one message to one member.
    $smsMember = the member (profile page), or null to search for one (SMS logs page).
--}}
@php
    $quota = \App\Services\SmsService::quota();
    $gatewayOn = app(\App\Services\SmsService::class)->gatewayReady();
    $reopen = old('_form') === 'single_sms';
    $firstName = $smsMember ? \Illuminate\Support\Str::of($smsMember->full_name)->before(' ')->toString() : '';
    $selectedId = old('member_id', $smsMember?->id);
    $selectedLabel = $smsMember ? $smsMember->full_name.' - '.($smsMember->phone ?: 'no mobile number')
        : ($reopen && $selectedId ? optional(\App\Models\Member::find($selectedId), fn ($m) => $m->full_name.' - '.$m->phone) : '');
@endphp
<div class="modal fade" id="sendSmsModal" tabindex="-1" aria-labelledby="sendSmsTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-fullscreen-sm-down">
        <form method="POST" action="{{ route('sms.send') }}" class="modal-content" id="sendSmsForm">
            @csrf
            <input type="hidden" name="_form" value="single_sms">
            <input type="hidden" name="member_id" id="smsMemberId" value="{{ $selectedId }}">

            <div class="modal-header">
                <h5 class="modal-title" id="sendSmsTitle">Send SMS</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>

            <div class="modal-body">
                @unless($gatewayOn)
                    <div class="alert alert-warning small mb-3">SMS sending is switched off (System Settings &rsaquo; SMS Gateway), so messages cannot be sent right now.</div>
                @endunless

                <div class="mb-3">
                    <label class="form-label" for="{{ $smsMember ? 'smsTo' : 'smsMemberSearch' }}">To</label>
                    @if($smsMember)
                        <div class="form-control bg-light" id="smsTo">{{ $selectedLabel }}</div>
                        @unless($smsMember->phone)
                            <div class="form-text text-danger">This member has no mobile number. Add one with Edit first.</div>
                        @endunless
                    @else
                        <input type="text" class="form-control" id="smsMemberSearch" placeholder="Search by name, phone or member number..." autocomplete="off" value="{{ $selectedLabel }}">
                        <div class="list-group mt-1" id="smsMemberResults"></div>
                    @endif
                </div>

                <div class="mb-1">
                    <label class="form-label" for="smsMessage">Message</label>
                    <textarea name="message" id="smsMessage" class="form-control" rows="5" maxlength="480" required
                              placeholder="Type your message...">{{ old('message', $firstName ? 'Dear '.$firstName.', ' : '') }}</textarea>
                </div>
                <div class="d-flex flex-wrap justify-content-between gap-2 small">
                    <span><span id="smsChars">0</span> characters &middot; <strong><span id="smsUnits">1</span> SMS</strong></span>
                    <span class="text-muted">
                        @if($quota['limit'] > 0)
                            {{ number_format($quota['remaining']) }} of {{ number_format($quota['limit']) }} SMS left this year
                        @else
                            No annual limit set
                        @endif
                    </span>
                </div>
                <div class="form-text">Every 160 characters counts as one SMS. Up to 480 characters (3 SMS).</div>
            </div>

            <div class="modal-footer">
                <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
                <button class="btn btn-primary" id="smsSendBtn" @disabled(! $gatewayOn || ($smsMember && ! $smsMember->phone))>
                    <i class="bi bi-send me-1"></i>Send
                </button>
            </div>
        </form>
    </div>
</div>

@push('scripts')
<script>
(function () {
    var modal = document.getElementById('sendSmsModal');
    if (!modal) return;
    var form = document.getElementById('sendSmsForm'),
        text = document.getElementById('smsMessage'),
        idInput = document.getElementById('smsMemberId'),
        remaining = @json($quota['limit'] > 0 ? $quota['remaining'] : null);

    // Live character / SMS count (160 characters = 1 SMS).
    function count() {
        var n = text.value.length, units = Math.max(1, Math.ceil(n / 160));
        document.getElementById('smsChars').textContent = n;
        var u = document.getElementById('smsUnits');
        u.textContent = units;
        u.parentNode.classList.toggle('text-danger', remaining !== null && units > remaining);
    }
    text.addEventListener('input', count);
    count();

    // Put the cursor at the end of "Dear Name, " when the pop-up opens.
    modal.addEventListener('shown.bs.modal', function () {
        var search = document.getElementById('smsMemberSearch');
        if (search && !idInput.value) { search.focus(); return; }
        text.focus();
        text.setSelectionRange(text.value.length, text.value.length);
    });

    // Member search (SMS logs page only).
    var search = document.getElementById('smsMemberSearch'), results = document.getElementById('smsMemberResults'), timer, greeting = '';
    if (search) {
        search.addEventListener('input', function () {
            clearTimeout(timer);
            idInput.value = '';
            var q = search.value.trim();
            if (q.length < 2) { results.innerHTML = ''; return; }
            timer = setTimeout(function () {
                fetch(@json(route('members.search')) + '?q=' + encodeURIComponent(q), { headers: { 'Accept': 'application/json' } })
                    .then(function (r) { return r.json(); })
                    .then(function (rows) {
                        results.innerHTML = '';
                        if (!rows.length) { results.innerHTML = '<div class="list-group-item text-muted small">No members found.</div>'; return; }
                        rows.forEach(function (r) {
                            var b = document.createElement('button');
                            b.type = 'button';
                            b.className = 'list-group-item list-group-item-action small';
                            b.textContent = r.text;
                            b.addEventListener('click', function () {
                                search.value = r.text;
                                idInput.value = r.id;
                                results.innerHTML = '';
                                // Greet the chosen member unless a message has already been typed.
                                var first = r.text.split(' ')[0];
                                if (!text.value.trim() || text.value === greeting) {
                                    greeting = 'Dear ' + first + ', ';
                                    text.value = greeting;
                                    count();
                                }
                                text.focus();
                                text.setSelectionRange(text.value.length, text.value.length);
                            });
                            results.appendChild(b);
                        });
                    });
            }, 250);
        });
    }

    form.addEventListener('submit', function (e) {
        if (!idInput.value) { e.preventDefault(); alert('Please choose the member from the search results.'); return; }
        if (!text.value.trim()) { e.preventDefault(); text.focus(); }
    });

    @if($reopen)
        bootstrap.Modal.getOrCreateInstance(modal).show();
    @endif
})();
</script>
@endpush
