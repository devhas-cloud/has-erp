@extends('layouts.app')

@section('title', 'WhatsApp Outbox')
@section('page-title', 'WhatsApp Outbox')

@section('styles')
@include('partials.list-toolbar')
<style>
    .wo-cards { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 12px; margin-bottom: 16px; }
    @media (max-width: 991.98px) { .wo-cards { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
    @media (max-width: 575.98px) { .wo-cards { grid-template-columns: 1fr; } }
    .wo-card { background: #fff; border: 1px solid var(--card-border); border-radius: var(--radius-sm, 8px); padding: 12px 14px; text-align: left; width: 100%; }
    button.wo-card { cursor: pointer; transition: border-color .15s, background-color .15s; }
    button.wo-card:hover { border-color: var(--accent); }
    button.wo-card.active { border-color: var(--accent); background-color: var(--accent-subtle); }
    .wo-card-label { font-size: 11.5px; font-weight: 600; text-transform: uppercase; letter-spacing: .03em; color: var(--text-muted); }
    .wo-card-value { font-size: 18px; font-weight: 700; color: var(--text-primary); margin-top: 2px; font-variant-numeric: tabular-nums; }
    .wo-card-sub { font-size: 12px; color: var(--text-muted); margin-top: 2px; min-height: 18px; }
    .wo-state { display: inline-block; font-size: 12px; font-weight: 600; padding: 2px 9px; border-radius: 999px; }
    .wo-badge { display: inline-block; font-size: 11px; font-weight: 600; padding: 2px 8px; border-radius: 999px; white-space: nowrap; }
    .wo-ok { background: #dcfce7; color: #065f46; }
    .wo-info { background: #e0f2fe; color: #075985; }
    .wo-warn { background: #fef3c7; color: #92400e; }
    .wo-bad { background: #fee2e2; color: #991b1b; }
    .wo-muted { background: #f3f4f6; color: #4b5563; }
    .wo-sub { font-size: 11.5px; color: var(--text-muted); }
    .wo-preview { font-size: 12.5px; color: var(--text-primary); max-width: 420px; }
    .wo-error { font-size: 11.5px; color: #b91c1c; margin-top: 2px; }
    .wo-chip { display: inline-block; font-size: 10.5px; font-weight: 600; padding: 1px 7px; border-radius: 999px; background: #f3f4f6; color: #4b5563; }
    .wo-message { white-space: pre-wrap; font-family: inherit; font-size: 12.5px; background: #f0fdf4; border: 1px solid #bbf7d0; border-radius: var(--radius-sm, 8px); padding: 12px; max-height: 360px; overflow: auto; margin: 0; }
    .wo-dl { display: grid; grid-template-columns: 140px 1fr; gap: 6px 12px; font-size: 13px; margin: 0; }
    .wo-dl dt { color: var(--text-muted); font-weight: 500; }
    .wo-dl dd { margin: 0; word-break: break-word; }
</style>
@endsection

@section('content')
<div class="page-header">
    <div>
        <h1 class="page-header-title">WhatsApp Outbox</h1>
        <p class="page-header-sub">Every WhatsApp message from the ERP is queued here first, then sent one by one by the queue worker. Failed messages are retried automatically; messages that are not sent within their validity period expire.</p>
    </div>
    @if($canCreate)
    <div class="page-header-actions">
        <button type="button" class="btn-ghost" id="wo-test-btn">Send Test Message</button>
        <button type="button" class="btn-ghost" id="wo-pause-btn" style="display:none">Pause Sending</button>
        <button type="button" class="btn-accent" id="wo-resume-btn" style="display:none">Resume Sending</button>
    </div>
    @endif
</div>

@unless($configured)
    <div class="alert alert-warning py-2 small">The WhatsApp gateway is not configured on this server (<code>WABAILEYS_URL</code>, <code>WABAILEYS_API_KEY</code>, <code>WABAILEYS_SENDER_PHONE</code> in <code>.env</code>). Messages are not queued until it is configured.</div>
@endunless

<div class="alert alert-danger py-2 small" id="wo-paused-alert" style="display:none" role="alert">
    <strong>Sending is paused.</strong> <span id="wo-paused-reason"></span>
    New messages are held and go out after sending is resumed (unless they expire first).
</div>

<div class="wo-cards" id="wo-cards">
    <div class="wo-card">
        <div class="wo-card-label">Gateway</div>
        <div class="wo-card-value"><span class="wo-state wo-muted" id="wo-gateway">Checking…</span></div>
        <div class="wo-card-sub" id="wo-gateway-sub"></div>
    </div>
    <div class="wo-card">
        <div class="wo-card-label">Queue worker</div>
        <div class="wo-card-value"><span class="wo-state wo-muted" id="wo-worker">—</span></div>
        <div class="wo-card-sub" id="wo-worker-sub"></div>
    </div>
    <button type="button" class="wo-card" data-card-status="queued" aria-pressed="false">
        <div class="wo-card-label">Waiting to send</div>
        <div class="wo-card-value" id="wo-waiting">—</div>
        <div class="wo-card-sub" id="wo-waiting-sub"></div>
    </button>
    <button type="button" class="wo-card" data-card-status="failed" aria-pressed="false">
        <div class="wo-card-label">Today</div>
        <div class="wo-card-value" id="wo-today">—</div>
        <div class="wo-card-sub" id="wo-today-sub"></div>
    </button>
</div>

<div class="card-custom fade-in">
    <div class="card-header-custom">
        <span>Messages</span>
        <span class="wo-sub">History is kept for {{ \App\Models\WhatsAppMessage::RETENTION_DAYS }} days.</span>
    </div>
    <div class="card-body-custom p-2">
        <div class="list-toolbar" id="wo-toolbar">
            <div class="lt-search">
                <i class="fa fa-magnifying-glass"></i>
                <input type="search" class="form-control" data-search placeholder="Search recipient, number, message…" autocomplete="off" aria-label="Search">
                <button type="button" class="lt-clear" title="Clear search" aria-label="Clear search"><i class="fa fa-xmark"></i></button>
            </div>
            <select class="form-select" data-filter="status" data-status-select aria-label="Status" id="wo-status-filter">
                <option value="" data-label="All Statuses">All Statuses</option>
                @foreach(\App\Models\WhatsAppMessage::STATUS_LABELS as $key => $label)
                    <option value="{{ $key }}" data-label="{{ $label }}">{{ $label }}</option>
                @endforeach
            </select>
            <select class="form-select" data-filter="module" aria-label="Module">
                <option value="">All Modules</option>
                @foreach($moduleLabels as $key => $label)
                    <option value="{{ $key }}">{{ $label }}</option>
                @endforeach
            </select>
            <select class="form-select" data-filter="channel" aria-label="Channel">
                <option value="">Personal & Group</option>
                <option value="personal">Personal</option>
                <option value="group">Group</option>
            </select>
            <div class="lt-date" title="Created date">
                <input type="date" class="form-control" data-filter="date_from" aria-label="From date">
                <span>–</span>
                <input type="date" class="form-control" data-filter="date_to" aria-label="To date">
            </div>
            <button type="button" class="btn btn-sm btn-outline-secondary lt-reset" data-reset disabled>Reset <span class="badge rounded-pill ms-1" style="display:none">0</span></button>
        </div>
        <div class="table-responsive">
            <table id="wo-table" class="table table-custom align-middle mb-0" style="width:100%">
                <thead>
                    <tr>
                        <th style="width:130px">Created</th>
                        <th style="width:200px">Recipient</th>
                        <th style="width:180px">Module · Event</th>
                        <th>Message</th>
                        <th style="width:120px">Status</th>
                        <th class="text-center" style="width:130px">Actions</th>
                    </tr>
                </thead>
            </table>
        </div>
    </div>
</div>
@endsection

@push('modals')
<div class="modal fade" id="wo-detail-modal" tabindex="-1" aria-labelledby="wo-detail-title" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="wo-detail-title">WhatsApp Message</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body" id="wo-detail-body"></div>
            <div class="modal-footer">
                @if($canCreate)
                <button type="button" class="btn btn-outline-danger btn-sm" id="wo-detail-cancel" style="display:none">Cancel Message</button>
                <button type="button" class="btn btn-success btn-sm" id="wo-detail-resend" style="display:none">Resend</button>
                @endif
                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

@if($canCreate)
<div class="modal fade" id="wo-test-modal" tabindex="-1" aria-labelledby="wo-test-title" aria-hidden="true">
    <div class="modal-dialog">
        <form class="modal-content" id="wo-test-form">
            <div class="modal-header">
                <h5 class="modal-title" id="wo-test-title">Send Test Message</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p class="wo-sub mb-3">A short test message is queued like any other notification, so it also checks that the worker and the gateway are running.</p>
                <label class="form-label" for="wo-test-phone">WhatsApp number</label>
                <input type="text" class="form-control" id="wo-test-phone" name="phone" value="{{ auth()->user()->phone_number }}" placeholder="0812…" maxlength="30" required>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-success btn-sm">Queue Test Message</button>
            </div>
        </form>
    </div>
</div>
@endif
@endpush

@push('page-scripts')
<script>
const woUrls = {
    data: '{{ route("whatsapp-outbox.data") }}',
    status: '{{ route("whatsapp-outbox.status") }}',
    show: '{{ route("whatsapp-outbox.show", "__ID__") }}',
    resend: '{{ route("whatsapp-outbox.resend", "__ID__") }}',
    cancel: '{{ route("whatsapp-outbox.cancel", "__ID__") }}',
    pause: '{{ route("whatsapp-outbox.pause") }}',
    resume: '{{ route("whatsapp-outbox.resume") }}',
    test: '{{ route("whatsapp-outbox.test") }}'
};
const woCanAct = @json((bool) $canCreate);
const woCsrf = '{{ csrf_token() }}';
const woStatusClass = { sent: 'wo-ok', queued: 'wo-info', sending: 'wo-info', held: 'wo-warn', unknown: 'wo-warn', failed: 'wo-bad', cancelled: 'wo-muted', expired: 'wo-muted' };
let woTable = null;
let woToolbar = null;
let woDetailId = null;

function woEsc(v) {
    return $('<div>').text(v == null ? '' : String(v)).html();
}

function woBadge(status, label) {
    return '<span class="wo-badge ' + (woStatusClass[status] || 'wo-muted') + '">' + woEsc(label) + '</span>';
}

function woPost(url, data) {
    return $.ajax({ url: url, method: 'POST', data: Object.assign({ _token: woCsrf }, data || {}), headers: { Accept: 'application/json' } });
}

function woFail(xhr) {
    const json = xhr.responseJSON || {};
    const first = json.errors ? Object.values(json.errors)[0][0] : null;
    toastr.error(first || json.message || 'Request failed.');
}

function woRefresh() {
    woLoadStatus();
    if (woTable) woTable.ajax.reload(null, false);
}

function woLoadStatus() {
    $.getJSON(woUrls.status, function(s) {
        let gw, gwClass, gwSub = '';
        if (!s.configured) { gw = 'Not configured'; gwClass = 'wo-muted'; gwSub = 'Set the gateway in .env'; }
        else if (s.session === true) { gw = 'Connected'; gwClass = 'wo-ok'; gwSub = 'Sender number is online'; }
        else if (s.session === false) { gw = 'Disconnected'; gwClass = 'wo-bad'; gwSub = 'Sender number needs to reconnect'; }
        else { gw = 'Unreachable'; gwClass = 'wo-bad'; gwSub = 'Gateway does not respond'; }
        $('#wo-gateway').attr('class', 'wo-state ' + gwClass).text(gw);
        $('#wo-gateway-sub').text(gwSub);

        $('#wo-worker').attr('class', 'wo-state ' + (s.worker_alive ? 'wo-ok' : 'wo-bad')).text(s.worker_alive ? 'Running' : 'Not running');
        $('#wo-worker-sub').text(s.worker_seen ? 'Last seen ' + s.worker_seen : 'Never seen — start supervisor program has-erp-wa');

        $('#wo-waiting').text(Num.format(s.waiting, 0) + (s.held ? ' · ' + Num.format(s.held, 0) + ' held' : ''));
        $('#wo-waiting-sub').text(s.oldest_waiting ? 'Oldest queued ' + s.oldest_waiting : (s.waiting ? '' : 'Queue is empty'));

        $('#wo-today').text(Num.format(s.today.sent, 0) + ' sent');
        $('#wo-today-sub').text(s.today.failed ? Num.format(s.today.failed, 0) + ' failed / need check · ' + Num.format(s.today.total, 0) + ' total' : Num.format(s.today.total, 0) + ' message(s) created today');

        $('#wo-paused-alert').toggle(!!s.paused);
        $('#wo-paused-reason').text(s.paused ? (s.paused_reason || '') + (s.paused_at ? ' Since ' + s.paused_at + (s.paused_by ? ' by ' + s.paused_by : '') + '.' : '') : '');
        if (woCanAct) {
            $('#wo-pause-btn').toggle(!s.paused);
            $('#wo-resume-btn').toggle(!!s.paused);
        }
    });
}

function woOpenDetail(id) {
    woDetailId = id;
    $('#wo-detail-body').html('<div class="wo-sub">Loading…</div>');
    $('#wo-detail-resend, #wo-detail-cancel').hide();
    bootstrap.Modal.getOrCreateInstance(document.getElementById('wo-detail-modal')).show();
    $.getJSON(woUrls.show.replace('__ID__', id), function(m) {
        const rows = [
            ['Status', woBadge(m.status, m.status_label) + (m.attempts ? ' <span class="wo-sub">· ' + m.attempts + ' attempt(s)</span>' : '')],
            ['Recipient', woEsc(m.target_label) + ' <span class="wo-sub">' + woEsc(m.target) + '</span> <span class="wo-chip">' + (m.channel === 'group' ? 'Group' : 'Personal') + '</span>'],
            ['Module · Event', woEsc(m.module_label) + ' · ' + woEsc(m.event)],
            ['Reference', m.reference ? woEsc(m.reference) : '—'],
            ['Created', woEsc(m.created_at) + ' <span class="wo-sub">by ' + woEsc(m.creator) + '</span>'],
            ['Sent', m.sent_at ? woEsc(m.sent_at) : '—'],
            ['Next attempt', m.available_at ? woEsc(m.available_at) : '—'],
            ['Valid until', m.expires_at ? woEsc(m.expires_at) : '—'],
            ['WhatsApp ID', m.wa_message_id ? woEsc(m.wa_message_id) : '—']
        ];
        if (m.last_error) rows.push(['Last error', '<span style="color:#b91c1c">' + (m.http_status ? 'HTTP ' + m.http_status + ' — ' : '') + woEsc(m.last_error) + '</span>']);
        let html = '<dl class="wo-dl mb-3">' + rows.map(r => '<dt>' + r[0] + '</dt><dd>' + r[1] + '</dd>').join('') + '</dl>';
        html += '<div class="wo-card-label mb-1">Message</div><pre class="wo-message">' + woEsc(m.message) + '</pre>';
        $('#wo-detail-body').html(html);
        $('#wo-detail-title').text('WhatsApp Message #' + m.id);
        $('#wo-detail-resend').toggle(!!m.can_resend);
        $('#wo-detail-cancel').toggle(!!m.can_cancel);
    }).fail(woFail);
}

function woResend(id) {
    Swal.fire({ title: 'Resend this message?', text: 'Messages marked "Needs check" may already have arrived — confirm with the recipient first to avoid a duplicate.', icon: 'question', showCancelButton: true, confirmButtonText: 'Yes, Resend', cancelButtonText: 'Cancel' })
        .then(r => {
            if (!r.isConfirmed) return;
            woPost(woUrls.resend.replace('__ID__', id)).done(res => {
                toastr.success(res.message);
                bootstrap.Modal.getInstance(document.getElementById('wo-detail-modal'))?.hide();
                woRefresh();
            }).fail(woFail);
        });
}

function woCancel(id) {
    Swal.fire({ title: 'Cancel this message?', text: 'It will not be sent. You can still resend it later.', icon: 'warning', showCancelButton: true, confirmButtonText: 'Yes, Cancel Message', cancelButtonText: 'Back', confirmButtonColor: '#dc2626' })
        .then(r => {
            if (!r.isConfirmed) return;
            woPost(woUrls.cancel.replace('__ID__', id)).done(res => {
                toastr.success(res.message);
                bootstrap.Modal.getInstance(document.getElementById('wo-detail-modal'))?.hide();
                woRefresh();
            }).fail(woFail);
        });
}

function woSyncCards() {
    const status = $('#wo-status-filter').val();
    $('[data-card-status]').each(function() {
        const on = $(this).data('card-status') === status;
        $(this).toggleClass('active', on).attr('aria-pressed', on ? 'true' : 'false');
    });
}

$(document).ready(function() {
    woToolbar = ListToolbar('#wo-toolbar', function() { return woTable; });
    woTable = $('#wo-table').DataTable({
        layout: ListToolbar.layout,
        language: {
            zeroRecords: '<span style="color:var(--text-muted)">No messages match the search / filters.</span>',
            emptyTable: '<span style="color:var(--text-muted)">No WhatsApp messages yet.</span>'
        },
        processing: true,
        serverSide: true,
        pageLength: 25,
        ajax: { url: woUrls.data, data: function(d) { return woToolbar.params(d); } },
        order: [],
        columns: [
            { data: 'created_at', orderable: false,
                render: (d, t, r) => '<div style="font-variant-numeric:tabular-nums">' + woEsc(d) + '</div><div class="wo-sub">#' + r.id + (r.priority === 'low' ? ' · scheduled' : '') + '</div>' },
            { data: 'target_label', orderable: false,
                render: (d, t, r) => '<div>' + woEsc(d) + '</div><div class="wo-sub">' + (r.channel === 'group' ? '<span class="wo-chip">Group</span>' : woEsc(r.target)) + '</div>' },
            { data: 'module_label', orderable: false,
                render: (d, t, r) => '<div>' + woEsc(d) + '</div><div class="wo-sub">' + woEsc(r.event) + '</div>' },
            { data: 'preview', orderable: false,
                render: (d, t, r) => '<div class="wo-preview">' + woEsc(d) + '</div>' + (r.error && r.status !== 'sent' ? '<div class="wo-error">' + woEsc(r.error) + '</div>' : '') },
            { data: 'status', orderable: false,
                render: (d, t, r) => woBadge(d, r.status_label) + (r.attempts > 1 ? '<div class="wo-sub mt-1">' + r.attempts + ' attempts</div>' : '') },
            { data: 'id', orderable: false, className: 'text-center',
                render: function(d, t, r) {
                    let html = '<div class="d-flex justify-content-center align-items-center gap-1">';
                    html += '<button type="button" class="btn-icon" data-detail="' + d + '" title="Detail" aria-label="Detail"><i class="fa fa-eye"></i></button>';
                    if (woCanAct && r.can_resend) html += '<button type="button" class="btn btn-sm btn-outline-success py-0" data-resend="' + d + '">Resend</button>';
                    if (woCanAct && r.can_cancel && (r.status === 'queued' || r.status === 'held')) html += '<button type="button" class="btn-icon" data-cancel="' + d + '" title="Cancel message" aria-label="Cancel message"><i class="fa fa-xmark"></i></button>';
                    return html + '</div>';
                } }
        ]
    });
    woTable.on('xhr.dt', function(e, settings, json) { woToolbar.statusCounts(json); woSyncCards(); });

    $('#wo-table').on('click', '[data-detail]', function() { woOpenDetail($(this).data('detail')); });
    $('#wo-table').on('click', '[data-resend]', function() { woResend($(this).data('resend')); });
    $('#wo-table').on('click', '[data-cancel]', function() { woCancel($(this).data('cancel')); });
    $('#wo-detail-resend').on('click', () => woResend(woDetailId));
    $('#wo-detail-cancel').on('click', () => woCancel(woDetailId));

    // Kartu = filter cepat Status (klik lagi untuk membatalkan).
    $('[data-card-status]').on('click', function() {
        const status = $(this).data('card-status');
        const $sel = $('#wo-status-filter');
        $sel.val($sel.val() === status ? '' : status).trigger('change');
    });

    $('#wo-pause-btn').on('click', function() {
        Swal.fire({ title: 'Pause WhatsApp sending?', text: 'New messages are held until sending is resumed. Use this when the bot number has a problem.', input: 'text', inputPlaceholder: 'Reason (optional)', inputAttributes: { maxlength: 255, 'aria-label': 'Reason' }, icon: 'warning', showCancelButton: true, confirmButtonText: 'Pause Sending', cancelButtonText: 'Cancel', confirmButtonColor: '#dc2626' })
            .then(r => { if (r.isConfirmed) woPost(woUrls.pause, { reason: r.value || '' }).done(res => { toastr.success(res.message); woRefresh(); }).fail(woFail); });
    });
    $('#wo-resume-btn').on('click', function() {
        Swal.fire({ title: 'Resume WhatsApp sending?', text: 'Held messages that have not expired are queued again. Make sure the bot number is healthy first.', icon: 'question', showCancelButton: true, confirmButtonText: 'Resume Sending', cancelButtonText: 'Cancel' })
            .then(r => { if (r.isConfirmed) woPost(woUrls.resume).done(res => { toastr.success(res.message); woRefresh(); }).fail(woFail); });
    });
    $('#wo-test-btn').on('click', () => bootstrap.Modal.getOrCreateInstance(document.getElementById('wo-test-modal')).show());
    $('#wo-test-form').on('submit', function(e) {
        e.preventDefault();
        const $btn = $(this).find('[type=submit]').prop('disabled', true);
        woPost(woUrls.test, { phone: $('#wo-test-phone').val() })
            .done(res => { toastr.success(res.message); bootstrap.Modal.getInstance(document.getElementById('wo-test-modal'))?.hide(); woRefresh(); })
            .fail(woFail).always(() => $btn.prop('disabled', false));
    });

    woLoadStatus();
    // Segarkan berkala selama tidak ada modal terbuka.
    setInterval(function() { if (!document.hidden && !$('.modal.show').length) woRefresh(); }, 30000);
});
</script>
@endpush
