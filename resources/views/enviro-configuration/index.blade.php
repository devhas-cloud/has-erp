@extends('layouts.app')

@section('title', 'Quote Configuration')
@section('page-title', 'Quote Configuration')

@section('content')
<div class="page-header">
    <div>
        <h1 class="page-header-title">Quote Configuration</h1>
        <p class="page-header-sub">Manage quotation configurations (pH, Ammonia, COD, TSS and Flow) from quote tasks, plus instrument part templates.</p>
    </div>
    <div class="page-header-actions">
        @if($canCreate)
        <a href="{{ route('enviro-configuration.create') }}" class="btn-accent" id="btn-create-config">
            <i class="fa fa-plus"></i>
            <span>New Configuration</span>
        </a>
        <a href="{{ route('enviro-configuration.template-create') }}" class="btn-accent d-none" id="btn-create-template">
            <i class="fa fa-plus"></i>
            <span>New Template</span>
        </a>
        @endif
    </div>
</div>

<ul class="nav nav-tabs" id="wcTabs" role="tablist">
    <li class="nav-item" role="presentation">
        <button class="nav-link active" id="tab-config-tab" data-bs-toggle="tab" data-bs-target="#tab-config" type="button" role="tab">Configuration</button>
    </li>
    <li class="nav-item" role="presentation">
        <button class="nav-link" id="tab-template-tab" data-bs-toggle="tab" data-bs-target="#tab-template" type="button" role="tab">Template</button>
    </li>
</ul>

<div class="tab-content">
    <div class="tab-pane fade show active" id="tab-config" role="tabpanel">
        <div class="card-custom fade-in">
            <div class="card-header-custom">
                <span><i class="fa-solid fa-droplet me-2" style="color:var(--accent)"></i>Configuration List</span>
            </div>
            <div class="card-body-custom p-2">
                <div class="table-responsive">
                    <table id="enviro-config-table" class="table table-custom align-middle mb-0" style="width:100%">
                        <thead>
                            <tr>
                                <th style="width:50px">#</th>
                                <th>Opportunity</th>
                                <th>To (Company)</th>
                                <th>Date</th>
                                <th>Item</th>
                                <th>Created By</th>
                                <th>Status</th>
                                <th class="text-center" style="width:150px">Actions</th>
                            </tr>
                        </thead>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <div class="tab-pane fade" id="tab-template" role="tabpanel">
        <div class="card-custom fade-in mt-0">
            <div class="card-header-custom">
                <span><i class="fa-solid fa-bookmark me-2" style="color:var(--accent)"></i>Template List</span>
            </div>
            <div class="card-body-custom p-2">
                <div class="table-responsive">
                    <table id="enviro-template-table" class="table table-custom align-middle mb-0" style="width:100%">
                        <thead>
                            <tr>
                                <th style="width:50px">#</th>
                                <th>Name</th>
                                <th>Description</th>
                                <th>Item</th>
                                <th>Created By</th>
                                <th>Date</th>
                                <th class="text-center" style="width:150px">Actions</th>
                            </tr>
                        </thead>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>
@endsection

@push('modals')
{{-- Modal Reject --}}
<div class="modal fade" id="wcRejectModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h6 class="modal-title">Reject Configuration</h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="mb-2">
                    <label class="form-label">Rejection Reason <span class="text-danger">*</span></label>
                    <textarea id="wc-reject-note" class="form-control" rows="3" placeholder="A rejection reason is required"></textarea>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-danger btn-sm" id="btn-reject-wc">
                    <i class="fa fa-xmark me-1"></i> Tolak
                </button>
            </div>
        </div>
    </div>
</div>

{{-- Modal Track / Riwayat Versi --}}
<div class="modal fade" id="wcTrackModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header">
                <h6 class="modal-title"><i class="fa-solid fa-clock-rotate-left me-2" style="color:var(--accent)"></i>Version History</h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="table-responsive">
                    <table class="table table-custom align-middle mb-0">
                        <thead>
                            <tr>
                                <th>Version</th>
                                <th>Status</th>
                                <th>Created Date</th>
                                <th>Item</th>
                                <th>Created By</th>
                                <th class="text-center">Actions</th>
                            </tr>
                        </thead>
                        <tbody id="wc-track-body">
                            <tr>
                                <td colspan="6" class="config-card-empty">
                                    <span class="config-spinner"></span>Loading...
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>
@endpush

@section('scripts')
<script>
let wcRejectModalInstance = null;
let wcTable = null;
let wcRejectId = null;
let wcTrackModalInstance = null;
let tplTable = null;
let tplTableInit = false;

const wcShowUrl = '{{ route("enviro-configuration.show", "__ID__") }}';
const wcEditUrl = '{{ route("enviro-configuration.edit", "__ID__") }}';
const wcDeleteUrl = '{{ route("enviro-configuration.destroy", "__ID__") }}';
const wcSubmitUrl = '{{ route("enviro-configuration.submit", "__ID__") }}';
const wcApproveUrl = '{{ route("enviro-configuration.approve", "__ID__") }}';
const wcRejectUrl = '{{ route("enviro-configuration.reject", "__ID__") }}';
const wcVersionsUrl = '{{ route("enviro-configuration.versions", "__ID__") }}';
const tplShowUrl = '{{ route("enviro-configuration.template-show", "__ID__") }}';
const tplEditUrl = '{{ route("enviro-configuration.template-edit", "__ID__") }}';
const tplDeleteUrl = '{{ route("enviro-configuration.template-destroy", "__ID__") }}';
const tplDuplicateUrl = '{{ route("enviro-configuration.template-duplicate", "__ID__") }}';

const canCreate = {{ $canCreate ? 'true' : 'false' }};
const canUpdate = {{ $canUpdate ? 'true' : 'false' }};
const canDelete = {{ $canDelete ? 'true' : 'false' }};

function openTrackModal(id) {
    $('#wc-track-body').html('<tr><td colspan="6" class="config-card-empty"><span class="config-spinner"></span>Loading...</td></tr>');

    $.get(wcVersionsUrl.replace('__ID__', id), function(res) {
        var versions = res.versions || [];
        if (versions.length === 0) {
            $('#wc-track-body').html('<tr><td colspan="6" class="config-card-empty"><i class="fa-solid fa-inbox"></i>No version history yet.</td></tr>');
        } else {
            var html = '';
            versions.forEach(function(v) {
                var current = v.is_current ? ' <span class="badge" style="background:var(--accent);color:#fff;font-size:10px">AKTIF</span>' : '';
                html += '<tr>';
                html += '<td><strong>Version ' + v.version + '</strong>' + current + '</td>';
                html += '<td>' + v.status_badge + '</td>';
                html += '<td>' + v.date + '</td>';
                html += '<td class="text-center">' + v.item_count + '</td>';
                html += '<td>' + v.creator_name + '</td>';
                html += '<td class="text-center"><a href="' + v.show_url + '" class="btn-icon" title="View"><i class="fa fa-eye"></i></a></td>';
                html += '</tr>';
            });
            $('#wc-track-body').html(html);
        }
    }).fail(function() {
        $('#wc-track-body').html('<tr><td colspan="6" class="config-card-empty"><i class="fa-solid fa-triangle-exclamation"></i>Failed to load the history.</td></tr>');
    });

    if (!wcTrackModalInstance) {
        wcTrackModalInstance = new bootstrap.Modal(document.getElementById('wcTrackModal'));
    }
    wcTrackModalInstance.show();
}

function initWcTable() {
    if (wcTable) {
        wcTable.destroy();
    }

    wcTable = $('#enviro-config-table').DataTable({
        processing: true,
        serverSide: true,
        ajax: '{{ route("enviro-configuration.data") }}',
        order: [[1, 'desc']],
        columns: [
            { data: 'DT_RowIndex', orderable: false, searchable: false, className: 'text-center' },
            { data: 'opportunity_name', orderable: false, searchable: true,
                render: function(data, type, row) {
                    var badge = row.version > 1 ? ' <span class="badge" style="background:var(--accent-soft);color:var(--accent);font-size:10px;vertical-align:middle">v' + row.version + '</span>' : '';
                    return '<strong style="color:var(--text-primary)">' + data + '</strong>' + badge;
                }
            },
            { data: 'location', orderable: false, searchable: true,
                render: function(data) { return data || '<span style="color:var(--text-muted)">—</span>'; }
            },
            { data: 'date', orderable: true, searchable: false },
            { data: 'item_count', orderable: false, searchable: false, className: 'text-center' },
            { data: 'creator_name', orderable: false, searchable: true },
            { data: 'status_badge', orderable: false, searchable: false },
            {
                data: 'id', orderable: false, searchable: false, className: 'text-center',
                render: function(data, type, row) {
                    var btn = '<div class="d-flex justify-content-center gap-1">';
                    btn += '<button class="btn-icon" title="Track / History" onclick="openTrackModal(' + data + ')"><i class="fa fa-clock-rotate-left"></i></button>';
                    btn += '<a href="' + wcShowUrl.replace('__ID__', data) + '" class="btn-icon" title="Detail"><i class="fa fa-eye"></i></a>';
                    if (row.status === 'draft') {
                        btn += '<a href="' + wcEditUrl.replace('__ID__', data) + '" class="btn-icon" title="Edit"><i class="fa fa-pen"></i></a>';
                        btn += '<button class="btn-icon" title="Submit Approval" onclick="submitWc(' + data + ')"><i class="fa fa-paper-plane"></i></button>';
                        btn += '<button class="btn-icon" title="Delete" onclick="deleteWc(' + data + ')"><i class="fa fa-trash"></i></button>';
                    }
                    btn += '</div>';
                    return btn;
                }
            }
        ]
    });
}

function initTplTable() {
    if (tplTable) {
        tplTable.destroy();
    }

    tplTable = $('#enviro-template-table').DataTable({
        processing: true,
        serverSide: true,
        ajax: '{{ route("enviro-configuration.template-data") }}',
        order: [[1, 'asc']],
        columns: [
            { data: 'DT_RowIndex', orderable: false, searchable: false, className: 'text-center' },
            { data: 'name', orderable: true, searchable: true,
                render: function(data) { return '<strong style="color:var(--text-primary)">' + data + '</strong>'; }
            },
            { data: 'description', orderable: false, searchable: true,
                render: function(data) { return data || '<span style="color:var(--text-muted)">—</span>'; }
            },
            { data: 'item_count', orderable: false, searchable: false, className: 'text-center' },
            { data: 'creator_name', orderable: false, searchable: true },
            { data: 'created_at', orderable: true, searchable: false },
            {
                data: 'id', orderable: false, searchable: false, className: 'text-center',
                render: function(data, type, row) {
                    var btn = '<div class="d-flex justify-content-center gap-1">';
                    btn += '<a href="' + tplShowUrl.replace('__ID__', data) + '" class="btn-icon" title="Detail"><i class="fa fa-eye"></i></a>';
                    if (canCreate) {
                        btn += '<button class="btn-icon" title="Duplicate" onclick="duplicateTemplate(' + data + ')"><i class="fa fa-copy"></i></button>';
                    }
                    if (canUpdate) {
                        btn += '<a href="' + tplEditUrl.replace('__ID__', data) + '" class="btn-icon" title="Edit"><i class="fa fa-pen"></i></a>';
                    }
                    if (canDelete) {
                        btn += '<button class="btn-icon" title="Delete" onclick="deleteTemplate(' + data + ')"><i class="fa fa-trash"></i></button>';
                    }
                    btn += '</div>';
                    return btn;
                }
            }
        ]
    });
}

function deleteWc(id) {
    Swal.fire({
        title: 'Delete Configuration?',
        text: 'Configuration #' + id + ' will be permanently deleted.',
        icon: 'warning',
        showCancelButton: true,
        confirmButtonText: 'Yes, Delete',
        cancelButtonText: 'Cancel'
    }).then(function(result) {
        if (!result.isConfirmed) {
            return;
        }
        $.ajax({
            url: wcDeleteUrl.replace('__ID__', id),
            method: 'DELETE',
            headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}' }
        }).done(function(res) {
            toastr.success(res.message || 'Configuration deleted.');
            wcTable.ajax.reload();
        }).fail(function(xhr) {
            toastr.error(xhr.responseJSON && xhr.responseJSON.message ? xhr.responseJSON.message : 'Failed to delete.');
        });
    });
}

function duplicateTemplate(id) {
    Swal.fire({
        title: 'Duplicate Template?',
        text: 'Template #' + id + ' will be copied with the name "( copy )".',
        icon: 'question',
        showCancelButton: true,
        confirmButtonText: 'Ya, Duplicate',
        cancelButtonText: 'Cancel'
    }).then(function(result) {
        if (!result.isConfirmed) {
            return;
        }
        $.post(tplDuplicateUrl.replace('__ID__', id), { _token: '{{ csrf_token() }}' })
            .done(function(res) {
                toastr.success(res.message || 'Template duplicated.');
                tplTable.ajax.reload();
            }).fail(function(xhr) {
                toastr.error(xhr.responseJSON && xhr.responseJSON.message ? xhr.responseJSON.message : 'Failed to duplicate.');
            });
    });
}

function deleteTemplate(id) {
    Swal.fire({
        title: 'Delete Template?',
        text: 'Template #' + id + ' will be permanently deleted.',
        icon: 'warning',
        showCancelButton: true,
        confirmButtonText: 'Yes, Delete',
        cancelButtonText: 'Cancel'
    }).then(function(result) {
        if (!result.isConfirmed) {
            return;
        }
        $.ajax({
            url: tplDeleteUrl.replace('__ID__', id),
            method: 'DELETE',
            headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}' }
        }).done(function(res) {
            toastr.success(res.message || 'Template deleted.');
            tplTable.ajax.reload();
        }).fail(function(xhr) {
            toastr.error(xhr.responseJSON && xhr.responseJSON.message ? xhr.responseJSON.message : 'Failed to delete.');
        });
    });
}

function submitWc(id) {
    Swal.fire({
        title: 'Submit Approval?',
        text: 'The configuration will be submitted for approval. It cannot be edited after submission.',
        icon: 'question',
        showCancelButton: true,
        confirmButtonText: 'Ya, Submit',
        cancelButtonText: 'Cancel'
    }).then(function(result) {
        if (!result.isConfirmed) {
            return;
        }
        $.post(wcSubmitUrl.replace('__ID__', id), { _token: '{{ csrf_token() }}' })
            .done(function(res) {
                toastr.success(res.message || 'Configuration submitted for approval.');
                wcTable.ajax.reload();
            }).fail(function(xhr) {
                toastr.error(xhr.responseJSON && xhr.responseJSON.message ? xhr.responseJSON.message : 'Failed to submit.');
            });
    });
}

function approveWc(id) {
    Swal.fire({
        title: 'Approve Quotation?',
        text: 'Are you sure you want to approve this configuration?',
        icon: 'success',
        showCancelButton: true,
        confirmButtonText: 'Ya, Approve',
        cancelButtonText: 'Cancel'
    }).then(function(result) {
        if (!result.isConfirmed) {
            return;
        }
        $.post(wcApproveUrl.replace('__ID__', id), { _token: '{{ csrf_token() }}' })
            .done(function(res) {
                toastr.success(res.message || 'Configuration approved.');
                setTimeout(function() { window.location.reload(); }, 800);
            }).fail(function(xhr) {
                toastr.error(xhr.responseJSON && xhr.responseJSON.message ? xhr.responseJSON.message : 'Failed to approve.');
            });
    });
}

function openRejectModal(id) {
    wcRejectId = id;
    $('#wc-reject-note').val('');
    if (!wcRejectModalInstance) {
        wcRejectModalInstance = new bootstrap.Modal(document.getElementById('wcRejectModal'));
    }
    wcRejectModalInstance.show();
}

$(document).on('click', '#btn-reject-wc', function() {
    var note = $('#wc-reject-note').val().trim();
    if (!note) {
        toastr.error('A rejection reason is required.');
        return;
    }

    $('#btn-reject-wc').prop('disabled', true);

    $.ajax({
        url: wcRejectUrl.replace('__ID__', wcRejectId),
        method: 'POST',
        data: { _token: '{{ csrf_token() }}', approval_note: note }
    }).done(function(res) {
        toastr.success(res.message || 'Configuration rejected.');
        wcRejectModalInstance.hide();
        setTimeout(function() { window.location.reload(); }, 800);
    }).fail(function(xhr) {
        toastr.error(xhr.responseJSON && xhr.responseJSON.message ? xhr.responseJSON.message : 'Failed to reject.');
    }).always(function() {
        $('#btn-reject-wc').prop('disabled', false);
    });
});

$(document).ready(function() {
    initWcTable();

    $('#wcTabs button[data-bs-toggle="tab"]').on('shown.bs.tab', function(e) {
        var target = $(e.target).attr('data-bs-target');
        if (target === '#tab-template') {
            $('#btn-create-config').addClass('d-none');
            $('#btn-create-template').removeClass('d-none');
            if (!tplTableInit) {
                tplTableInit = true;
                initTplTable();
            } else if (tplTable) {
                tplTable.columns.adjust();
            }
        } else {
            $('#btn-create-template').addClass('d-none');
            $('#btn-create-config').removeClass('d-none');
            if (wcTable) {
                wcTable.columns.adjust();
            }
        }
    });
});
</script>
@endsection