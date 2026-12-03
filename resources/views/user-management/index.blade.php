@extends('layouts.app')

@section('title', 'User Management')
@section('page-title', 'User Management')

@section('content')
<div class="page-header">
    <div>
        <h1 class="page-header-title">User Management</h1>
        <p class="page-header-sub">Manage users who have access to the system</p>
    </div>
    <div class="page-header-actions d-flex gap-2">
        <a href="{{ route('user-management.export') }}" class="btn-ghost text-decoration-none">Export CSV</a>
        @if($canCreate)
        <button type="button" class="btn-ghost" id="btn-open-user-import">Import CSV</button>
        <a href="{{ route('user-management.create') }}" class="btn-accent">
            <i class="fa-solid fa-plus"></i>
            <span>Add User</span>
        </a>
        @endif
    </div>
</div>

<div class="card-custom fade-in">
    <div class="card-header-custom">
        <span><i class="fa-solid fa-users me-2" style="color:var(--accent)"></i>User List</span>
    </div>
    <div class="card-body-custom p-2">
        <div class="table-responsive">
            <table id="users-table" class="table table-custom align-middle mb-0" style="width:100%">
                <thead>
                    <tr>
                        <th style="width:50px">#</th>
                        <th>Full Name</th>
                        <th>Email</th>
                        <th>Division</th>
                        <th>Role</th>
                        <th>Task Role</th>
                        <th>Created</th>
                        <th class="text-center" style="width:140px">Actions</th>
                    </tr>
                </thead>
            </table>
        </div>
    </div>
</div>
@endsection

@push('modals')
{{-- Delete confirmation modal --}}
<form id="delete-form" method="POST" style="display:none">
    @csrf @method('DELETE')
</form>

@if($canCreate)
{{-- Import user + hak akses (CSV: satu baris per user, satu kolom per modul) --}}
<div class="modal fade" id="userImportModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header">
                <h6 class="modal-title">Import Users &amp; Access</h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body" style="font-size:13px">
                <p class="mb-2">One row per user. Columns <code>username</code>, <code>full_name</code>, <code>email</code>, <code>password</code>, <code>division</code>, <code>role</code>, <code>branch</code>, then one column per module (module name or code).</p>
                <p class="mb-2">Fill each module cell with the access letters, e.g. <code>CRU</code>; leave it empty for no access.</p>
                <table class="table table-sm table-bordered mb-2" style="max-width:420px">
                    <tbody>
                        <tr><td class="fw-bold text-center" style="width:40px">C</td><td>Create</td><td class="fw-bold text-center" style="width:40px">D</td><td>Delete</td></tr>
                        <tr><td class="fw-bold text-center">R</td><td>Read</td><td class="fw-bold text-center">A</td><td>Approve</td></tr>
                        <tr><td class="fw-bold text-center">U</td><td>Update</td><td></td><td></td></tr>
                    </tbody>
                </table>
                <ul class="mb-2 ps-3" style="color:var(--text-secondary)">
                    <li>Users are matched by username. A new user needs full_name, email and password (min. 6 characters).</li>
                    <li>For an existing user, an empty password, email or full_name keeps the current value; an empty division or branch clears it.</li>
                    <li>Access is replaced only for the module columns in the file; modules without a column stay as they are.</li>
                    <li>The whole file is checked first: if any row has an error, nothing is saved.</li>
                </ul>
                <div class="mb-3">
                    <a href="{{ route('user-management.import-template') }}">Download empty template</a>
                    <span style="color:var(--text-muted)">or use <a href="{{ route('user-management.export') }}">Export CSV</a> as a starting point.</span>
                </div>
                <label class="form-label" for="user-import-file" style="font-size:12px;font-weight:600">CSV file</label>
                <input type="file" id="user-import-file" class="form-control" accept=".csv,.txt">
                <small style="color:var(--text-muted)">Max 5 MB. Comma or semicolon separated (Excel "CSV UTF-8").</small>
                <div id="user-import-result" class="mt-3" style="display:none"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Close</button>
                <button type="button" class="btn btn-primary btn-sm" id="btn-user-import">Upload &amp; Import</button>
            </div>
        </div>
    </div>
</div>
@endif
@endpush

@section('scripts')
<script>
const canUpdate = {{ $canUpdate ? 'true' : 'false' }};
const canDelete = {{ $canDelete ? 'true' : 'false' }};
const showUrl = '{{ route("user-management.show", "__ID__") }}';
const editUrl = '{{ route("user-management.edit", "__ID__") }}';
const deleteUrl = '{{ route("user-management.destroy", "__ID__") }}';

let usersTable = null;

function initUsersTable() {
    if (usersTable) {
        usersTable.destroy();
    }

    usersTable = $('#users-table').DataTable({
        processing: true,
        serverSide: true,
        ajax: '{{ route("user-management.data") }}',
        columns: [
            { data: 'DT_RowIndex', orderable: false, searchable: false, className: 'text-center' },
            {
                data: 'name_display', orderable: true, searchable: true,
                render: function(data, type, row) {
                    var avatar = row.icon
                        ? '<img src="' + row.icon + '" class="avatar-circle" alt="" style="background:transparent">'
                        : '<div class="avatar-circle">' + row.initials + '</div>';
                    return '<div style="display:flex;align-items:center;gap:10px">' +
                        avatar +
                        '<strong style="color:var(--text-primary);font-weight:600">' + row.name_display + '</strong>' +
                        '</div>';
                }
            },
            { data: 'email', orderable: true, searchable: true,
                render: function(data) {
                    return '<span style="color:var(--text-secondary)">' + data + '</span>';
                }
            },
            {
                data: 'division_name', orderable: false, searchable: true,
                render: function(data, type, row) {
                    var html = data ? data : '<span style="color:var(--text-muted)">—</span>';
                    if (row.salesperson) {
                        html += ' <span class="status-badge" style="background:var(--success-soft);color:#065f46;font-size:10.5px" title="Tracked on the Task Planner Dashboard">'
                            + '<i class="fa-solid fa-briefcase" style="font-size:9px"></i> Salesperson</span>';
                    }
                    if (row.intern) {
                        html += ' <span class="status-badge" style="background:#fef3c7;color:#92400e;font-size:10.5px" title="Intern account">'
                            + '<i class="fa-solid fa-graduation-cap" style="font-size:9px"></i> Intern</span>';
                    }
                    if (row.branch_name) {
                        html += '<div style="font-size:11.5px;color:var(--text-muted)"><i class="fa-solid fa-code-branch" style="font-size:10px"></i> ' + $('<div>').text(row.branch_name).html() + '</div>';
                    }
                    return html;
                }
            },
            {
                data: 'role', orderable: true, searchable: true,
                render: function(data) {
                    if (data === 'Admin') {
                        return '<span class="status-badge" style="background:var(--danger-soft);color:#7f1d1d">' +
                            '<i class="fa-solid fa-shield-halved" style="font-size:10px"></i> Admin</span>';
                    }
                    return '<span class="status-badge" style="background:var(--info-soft);color:#1e40af">' +
                        '<i class="fa-solid fa-user" style="font-size:10px"></i> User</span>';
                }
            },
            {
                data: 'task_role_name', orderable: false, searchable: true,
                render: function(data) {
                    return data
                        ? '<span class="status-badge" style="background:var(--accent-soft);color:var(--accent)">' + data + '</span>'
                        : '<span style="color:var(--text-muted)">—</span>';
                }
            },
            { data: 'created_at', orderable: true, searchable: false,
                render: function(data) {
                    return '<span style="color:var(--text-muted);font-size:13px">' + data + '</span>';
                }
            },
            {
                data: null,
                orderable: false,
                searchable: false,
                className: 'text-center',
                render: function(data, type, row) {
                    var html = '<div style="display:flex;gap:5px;justify-content:center">';
                    html += '<a href="' + showUrl.replace('__ID__', row.id) + '" class="btn-icon" title="Detail"><i class="fa-solid fa-eye"></i></a>';
                    if (canUpdate) {
                        html += '<a href="' + editUrl.replace('__ID__', row.id) + '" class="btn-icon" title="Edit"><i class="fa-solid fa-pen"></i></a>';
                    }
                    if (canDelete) {
                        html += '<button type="button" class="btn-icon danger btn-delete-user" title="Delete" data-id="' + row.id + '"><i class="fa-solid fa-trash-can"></i></button>';
                    }
                    html += '</div>';
                    return html;
                }
            }
        ],
        order: [[0, 'asc']],
        pageLength: 10,
        lengthMenu: [10, 15, 25, 50, 100],
    });
}

$(document).on('click', '.btn-delete-user', function() {
    const id = $(this).data('id');
    Swal.fire({
        title: 'Are you sure?',
        text: 'Deleted data cannot be recovered!',
        icon: 'warning',
        showCancelButton: true,
        confirmButtonText: 'Yes, delete!',
        cancelButtonText: 'Cancel',
        confirmButtonColor: '#ef4444',
        cancelButtonColor: '#64748b',
        reverseButtons: true,
    }).then(function(result) {
        if (result.isConfirmed) {
            $.ajax({
                url: deleteUrl.replace('__ID__', id),
                type: 'POST',
                data: {
                    _token: '{{ csrf_token() }}',
                    _method: 'DELETE'
                },
                success: function(res) {
                    toastr.success('User deleted.');
                    if (usersTable) usersTable.ajax.reload(null, false);
                },
                error: function() {
                    toastr.error('Failed to delete the user.');
                }
            });
        }
    });
});

// ── Import CSV user + hak akses ──
$('#btn-open-user-import').on('click', function() {
    $('#user-import-file').val('');
    $('#user-import-result').hide().empty();
    bootstrap.Modal.getOrCreateInstance(document.getElementById('userImportModal')).show();
});

$('#btn-user-import').on('click', function() {
    var file = document.getElementById('user-import-file').files[0];
    if (!file) {
        toastr.error('Select a CSV file first.');
        return;
    }
    var $btn = $(this).prop('disabled', true).text('Importing...');
    var formData = new FormData();
    formData.append('file', file);
    formData.append('_token', '{{ csrf_token() }}');
    var esc = function(v) { return $('<div>').text(v).html(); };

    $.ajax({
        url: '{{ route("user-management.import") }}',
        type: 'POST',
        data: formData,
        processData: false,
        contentType: false,
        headers: { Accept: 'application/json' }
    }).done(function(res) {
        $('#user-import-result').html('<div class="alert alert-success py-2 mb-0">' + esc(res.message) + '</div>').show();
        if (usersTable) usersTable.ajax.reload(null, false);
    }).fail(function(xhr) {
        var res = xhr.responseJSON || {};
        var errors = res.errors || [];
        // Error validasi Laravel (file) berbentuk objek {field: [pesan]}.
        if (!Array.isArray(errors)) errors = Object.values(errors).flat();
        var html = '<div class="alert alert-danger py-2 mb-0"><div class="fw-bold mb-1">' + esc(res.message || 'Failed to import the file.') + '</div>';
        if (errors.length) {
            html += '<ul class="mb-0 ps-3" style="max-height:220px;overflow:auto">' + errors.map(function(e) { return '<li>' + esc(e) + '</li>'; }).join('') + '</ul>';
        }
        $('#user-import-result').html(html + '</div>').show();
    }).always(function() {
        $btn.prop('disabled', false).text('Upload & Import');
    });
});

initUsersTable();
</script>
@endsection
