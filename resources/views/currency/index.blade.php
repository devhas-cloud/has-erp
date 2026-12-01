@extends('layouts.app')

@section('title', 'Currency Management')
@section('page-title', 'Currency Management')

@section('styles')
<style>
    .info-table td { padding: 7px 0; vertical-align: top; line-height: 1.45; }
    .info-table td:first-child {
        color: var(--text-muted);
        width: 140px;
        font-size: 12px;
        font-weight: 500;
        white-space: nowrap;
        padding-right: 12px;
    }
    .info-table td:last-child {
        font-size: 13px;
        color: var(--text-primary);
        word-break: break-word;
    }
    .info-table tr + tr td { border-top: 1px solid var(--card-border); }
</style>
@endsection

@section('content')
<div class="page-header">
    <div>
        <h1 class="page-header-title">Currency Management</h1>
        <p class="page-header-sub">Manage currencies and exchange rates</p>
    </div>
    @if($canCreate)
    <div class="page-header-actions">
        <button type="button" class="btn-accent" onclick="openCreateModal()">
            <i class="fa fa-plus"></i>
            <span>Add Currency</span>
        </button>
    </div>
    @endif
</div>

<div class="card-custom fade-in">
    <div class="card-header-custom">
        <span><i class="fa-solid fa-money-bill me-2" style="color:var(--accent)"></i>Currency List</span>
    </div>
    <div class="card-body-custom p-2">
        <div class="table-responsive">
            <table id="currency-table" class="table table-custom align-middle mb-0" style="width:100%">
                <thead>
                    <tr>
                        <th style="width:50px">#</th>
                        <th>Name</th>
                        <th>Symbol</th>
                        <th>Exchange Rate</th>
                        <th>Base</th>
                        <th>Status</th>
                        <th class="text-center" style="width:130px">Actions</th>
                    </tr>
                </thead>
            </table>
        </div>
    </div>
</div>
@endsection

@push('modals')
{{-- Modal Create / Edit --}}
<div class="modal fade" id="currencyModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h6 class="modal-title" id="currencyModalTitle">Add Currency</h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <form id="currency-form" autocomplete="off">
                    <input type="hidden" id="currency-edit-id" value="">
                    <input type="hidden" id="currency-edit-is-base" value="">
                    <div class="mb-3">
                        <label class="form-label">Name / Code <span style="color:var(--danger)">*</span></label>
                        <input type="text" id="currency-name" class="form-control" maxlength="10"
                            placeholder="e.g. IDR, USD, EUR, GBP" required>
                        <div class="form-text">Standard currency code (ISO 4217), e.g. IDR / USD.</div>
                    </div>
                    <div class="row g-3">
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label class="form-label">Symbol</label>
                                <input type="text" id="currency-symbol" class="form-control" maxlength="10"
                                    placeholder="Rp / $ / € / £">
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label class="form-label">Status <span style="color:var(--danger)">*</span></label>
                                <select id="currency-status" class="form-select" required>
                                    <option value="Active">Active</option>
                                    <option value="Inactive">Inactive</option>
                                </select>
                            </div>
                        </div>
                    </div>
                    <div class="row g-3">
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label class="form-label">Exchange Rate <span style="color:var(--danger)">*</span></label>
                                <input type="text" inputmode="decimal" autocomplete="off" data-number="rate" id="currency-rate" class="form-control"
                                    placeholder="1" required>
                                <div class="form-text">1 unit of this currency = how many base units (e.g. USD 20000).</div>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label class="form-label">Set as Base</label>
                                <select id="currency-is-base" class="form-select">
                                    <option value="0">No</option>
                                    <option value="1">Yes</option>
                                </select>
                                <div class="form-text">Base = reference currency for rates. Only one allowed.</div>
                            </div>
                        </div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Description</label>
                        <textarea id="currency-description" class="form-control" rows="2"
                            placeholder="Additional notes (optional)"></textarea>
                    </div>
                </form>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-danger btn-sm" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary btn-sm" id="btn-save-currency">
                    <i class="fa fa-save me-1"></i> Save
                </button>
            </div>
        </div>
    </div>
</div>
@endpush

@section('scripts')
<script>
let currencyModalInstance = null;
let currencyTable = null;

const currencyEditUrl = '{{ route("currency.edit", "__ID__") }}';
const currencyUpdateUrl = '{{ route("currency.update", "__ID__") }}';
const currencyDeleteUrl = '{{ route("currency.destroy", "__ID__") }}';

function initCurrencyTable() {
    if (currencyTable) {
        currencyTable.destroy();
    }

    currencyTable = $('#currency-table').DataTable({
        processing: true,
        serverSide: true,
        ajax: '{{ route("currency.data") }}',
        order: [[1, 'asc']],
        columns: [
            { data: 'DT_RowIndex', orderable: false, searchable: false, className: 'text-center' },
            { data: 'name', orderable: true, searchable: true,
                render: function(data, type, row) {
                    return '<strong style="color:var(--text-primary);font-weight:700;letter-spacing:0.5px">' + data + '</strong>';
                }
            },
            { data: 'symbol', orderable: true, searchable: true,
                render: function(data, type, row) {
                    return data
                        ? '<span style="font-size:14px;font-weight:700">' + data + '</span>'
                        : '<span style="color:var(--text-muted)">—</span>';
                }
            },
            { data: 'rate_formatted', orderable: true, searchable: false, className: 'text-end',
                render: function(data, type, row) {
                    if (row.is_base) {
                        return '<strong>1.00</strong> <span class="status-badge status-active" style="padding:2px 8px;font-size:10px">Base</span>';
                    }
                    return '<strong>' + data + '</strong>';
                }
            },
            { data: 'is_base_label', orderable: true, searchable: false, className: 'text-center',
                render: function(data, type, row) {
                    return row.is_base
                        ? '<span class="status-badge status-active">Base</span>'
                        : '<span style="color:var(--text-muted);font-size:12px">—</span>';
                }
            },
            { data: 'status', orderable: true, searchable: false,
                render: function(data) {
                    if (data === 'Active') {
                        return '<span class="status-badge status-active">Active</span>';
                    }
                    return '<span class="status-badge" style="background:var(--danger-soft);color:#7f1d1d;">Inactive</span>';
                }
            },
            {
                data: 'id', orderable: false, searchable: false, className: 'text-center',
                render: function(data, type, row) {
                    var btn = '<div class="d-flex justify-content-center gap-1">';
                    @if($canUpdate)
                    btn += '<button class="btn-icon" title="Edit" onclick="openEditModal(' + data + ')"><i class="fa-solid fa-pen"></i></button>';
                    @endif
                    @if($canDelete)
                    btn += '<button class="btn-icon danger" title="Delete" onclick="deleteCurrency(' + data + ', \'' + row.name + '\')"><i class="fa-solid fa-trash-can"></i></button>';
                    @endif
                    btn += '</div>';
                    return btn;
                }
            }
        ]
    });
}

function resetCurrencyForm() {
    document.getElementById('currency-form').reset();
    document.getElementById('currency-edit-id').value = '';
    document.getElementById('currency-edit-is-base').value = '';
    document.getElementById('currency-status').value = 'Active';
    document.getElementById('currency-is-base').value = '0';
    $('#currency-form .is-invalid').removeClass('is-invalid');
}

function openCreateModal() {
    resetCurrencyForm();
    document.getElementById('currencyModalTitle').textContent = 'Add Currency';
    if (!currencyModalInstance) {
        currencyModalInstance = new bootstrap.Modal(document.getElementById('currencyModal'));
    }
    currencyModalInstance.show();
}

function openEditModal(id) {
    resetCurrencyForm();
    document.getElementById('currencyModalTitle').textContent = 'Edit Currency';

    $.get(currencyEditUrl.replace('__ID__', id), function(res) {
        var c = res.data;
        $('#currency-edit-id').val(c.id);
        $('#currency-edit-is-base').val(c.is_base ? '1' : '0');
        $('#currency-name').val(c.name || '');
        $('#currency-symbol').val(c.symbol || '');
        $('#currency-rate').val(c.rate ? Num.rate(c.rate) : '');
        $('#currency-is-base').val(c.is_base ? '1' : '0');
        $('#currency-status').val(c.status || 'Active');
        $('#currency-description').val(c.description || '');

        var isBase = !!c.is_base;
        if (isBase) {
            $('#currency-rate').prop('disabled', true).attr('placeholder', '1.00');
            $('#currency-status').val('Active').prop('disabled', true);
            $('#currency-is-base').prop('disabled', true);
        } else {
            $('#currency-rate').prop('disabled', false);
            $('#currency-status').prop('disabled', false);
            $('#currency-is-base').prop('disabled', false);
        }

        if (!currencyModalInstance) {
            currencyModalInstance = new bootstrap.Modal(document.getElementById('currencyModal'));
        }
        currencyModalInstance.show();
    }).fail(function(xhr) {
        toastr.error(xhr.responseJSON && xhr.responseJSON.message ? xhr.responseJSON.message : 'Failed to load the currency.');
    });
}

$(document).on('hidden.bs.modal', '#currencyModal', function() {
    $('#currency-rate').prop('disabled', false);
    $('#currency-status').prop('disabled', false);
    $('#currency-is-base').prop('disabled', false);
});

$(document).on('click', '#btn-save-currency', function() {
    var name = $('#currency-name').val().trim();
    var rate = Num.parseOrNull($('#currency-rate').val());
    if (rate === null) rate = '';
    var status = $('#currency-status').val();

    if (!name) { toastr.error('Currency name is required.'); $('#currency-name').addClass('is-invalid'); return; }
    if ($('#currency-is-base').val() === '0' && (rate === '' || isNaN(parseFloat(rate)) || parseFloat(rate) <= 0)) {
        toastr.error('The exchange rate must be greater than 0.'); $('#currency-rate').addClass('is-invalid'); return;
    }
    if (!status) { toastr.error('Status is required.'); return; }

    var id = $('#currency-edit-id').val();
    var isEdit = !!id;

    var payload = {
        name: name,
        symbol: $('#currency-symbol').val().trim(),
        rate: $('#currency-is-base').val() === '1' ? 1 : rate,
        is_base: $('#currency-is-base').val(),
        status: status,
        description: $('#currency-description').val().trim()
    };

    $('#btn-save-currency').prop('disabled', true).html('<i class="fa fa-spinner fa-spin me-1"></i> Saving...');

    $.ajax({
        url: isEdit ? currencyUpdateUrl.replace('__ID__', id) : '{{ route("currency.store") }}',
        method: isEdit ? 'PUT' : 'POST',
        data: payload,
        dataType: 'json',
        headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}' }
    }).done(function(res) {
        toastr.success(res.message || 'Currency saved.');
        currencyModalInstance.hide();
        currencyTable.ajax.reload();
    }).fail(function(xhr) {
        var msg = 'An error occurred while saving.';
        if (xhr.responseJSON) {
            if (xhr.responseJSON.errors) {
                var firstKey = Object.keys(xhr.responseJSON.errors)[0];
                msg = xhr.responseJSON.errors[firstKey][0];
                var fieldMap = {
                    name: 'currency-name',
                    symbol: 'currency-symbol',
                    rate: 'currency-rate',
                    is_base: 'currency-is-base',
                    status: 'currency-status',
                    description: 'currency-description'
                };
                $('#currency-form .is-invalid').removeClass('is-invalid');
                var target = fieldMap[firstKey] || firstKey;
                $('#' + target).addClass('is-invalid');
            } else if (xhr.responseJSON.message) {
                msg = xhr.responseJSON.message;
            }
        }
        toastr.error(msg);
    }).always(function() {
        $('#btn-save-currency').prop('disabled', false).html('<i class="fa fa-save me-1"></i> Save');
    });
});

function deleteCurrency(id, name) {
    Swal.fire({
        title: 'Delete Currency?',
        text: 'Currency "' + name + '" will be permanently deleted.',
        icon: 'warning',
        showCancelButton: true,
        confirmButtonText: 'Yes, Delete',
        cancelButtonText: 'Cancel'
    }).then(function(result) {
        if (!result.isConfirmed) {
            return;
        }
        $.ajax({
            url: currencyDeleteUrl.replace('__ID__', id),
            method: 'DELETE',
            headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}' }
        }).done(function(res) {
            toastr.success(res.message || 'Currency deleted.');
            currencyTable.ajax.reload();
        }).fail(function(xhr) {
            toastr.error(xhr.responseJSON && xhr.responseJSON.message ? xhr.responseJSON.message : 'Failed to delete.');
        });
    });
}

$(document).ready(function() {
    initCurrencyTable();
});
</script>
@endsection
