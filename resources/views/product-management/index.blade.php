@extends('layouts.app')

@section('title', 'Product Management')
@section('page-title', 'Product Management')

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
    .filter-bar { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
    .filter-bar select {
        padding: 5px 8px;
        border: 1px solid var(--card-border);
        border-radius: var(--radius-sm);
        font-size: 12px;
        background: var(--card-bg, #fff);
        color: var(--text-primary);
    }
    .filter-bar .select2-container .select2-selection--single {
        height: 30px;
        display: flex;
        align-items: center;
        font-size: 12px;
        border: 1px solid var(--card-border);
        border-radius: var(--radius-sm);
    }
    .filter-bar .select2-container .select2-selection--single .select2-selection__arrow {
        height: 28px;
    }
</style>
@endsection

@section('content')
<div class="page-header">
    <div>
        <h1 class="page-header-title">Product Management</h1>
        <p class="page-header-sub">Manage product master data</p>
    </div>
    @if($canCreate)
    <div class="page-header-actions">
        <button type="button" class="btn-accent" onclick="openCreateModal()">
            <i class="fa fa-plus"></i>
            <span>Add Product</span>
        </button>
    </div>
    @endif
</div>

<div class="card-custom fade-in">
    <div class="card-header-custom">
        <div style="display:flex;align-items:center;justify-content:space-between;width:100%;flex-wrap:wrap;gap:10px">
            <span><i class="fa-solid fa-box me-2" style="color:var(--accent)"></i>Product List</span>
            <div class="filter-bar">
                <select id="filter-category" onchange="productTable.ajax.reload()">
                    <option value="">All Categories</option>
                    @foreach($categories as $cat)
                        <option value="{{ $cat }}">{{ $cat }}</option>
                    @endforeach
                </select>
                <select id="filter-type" onchange="productTable.ajax.reload()">
                    <option value="">All Type</option>
                    @foreach($types as $t)
                        <option value="{{ $t }}">{{ $t }}</option>
                    @endforeach
                </select>
                <select id="filter-stock-kind" onchange="productTable.ajax.reload()">
                    <option value="">All stock types</option>
                    <option value="material">Material (by quantity)</option>
                    <option value="serial">Serialized item (SN)</option>
                </select>
                <select id="filter-division" onchange="productTable.ajax.reload()">
                    <option value="">All Divisions</option>
                    @foreach($divisions as $division)
                        <option value="{{ $division->id }}">{{ $division->division_name }}</option>
                    @endforeach
                </select>
                <select id="filter-status" onchange="productTable.ajax.reload()">
                    <option value="">All Status</option>
                    <option value="Active">Active</option>
                    <option value="Inactive">Inactive</option>
                </select>
                <a href="javascript:void(0)" class="btn btn-outline-secondary btn-sm me-2" title="Export Data" onclick="exportProducts()">
                    <i class="fa fa-download"></i>
                    <span>Export</span>
                </a>
                <button type="button" class="btn btn-outline-success btn-sm me-2" onclick="openImportModal()">
                    <i class="fa fa-upload"></i>
                    <span>Import</span>
                </button>
            </div>
        </div>
    </div>
    <div class="card-body-custom p-2">
        <div class="table-responsive">
            <table id="product-table" class="table table-custom align-middle mb-0" style="width:100%">
                <thead>
                    <tr>
                        <th style="width:50px">#</th>
                        <th>Product Name</th>
                        <th>Brand</th>
                        <th>Category</th>
                        <th>Type</th>
                        <th>Unit</th>
                        <th>Division</th>
                        @if($canViewPrice)
                        <th>Purchase Price</th>
                        @endif
                        @if($canViewSellingPrice)
                        <th>Selling Price</th>
                        @endif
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
<div class="modal fade" id="productModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header">
                <h6 class="modal-title" id="productModalTitle">Add Product</h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <form id="product-form" autocomplete="off">
                    <input type="hidden" id="product-edit-id" value="">
                    <div class="row g-3">
                        <div class="col-md-8">
                            <div class="mb-3">
                                <label class="form-label">Product Name <small class="text-muted">(optional)</small></label>
                                <input type="text" id="product-name" class="form-control" placeholder="Product name (may be empty; must be unique if filled)">
                            </div>
                        </div>
                        <div class="col-md-4">
                            <div class="mb-3">
                                <label class="form-label">Code <span style="color:var(--danger)">*</span></label>
                                <input type="text" id="product-code" class="form-control" placeholder="Unique product code" required>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label class="form-label">Brand</label>
                                <input type="text" id="product-brand" class="form-control" placeholder="Brand">
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label class="form-label">Category</label>
                                <input type="text" id="product-category" class="form-control" placeholder="Product category">
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label class="form-label">Type</label>
                                <input type="text" id="product-type" class="form-control" list="product-type-options" maxlength="50" autocomplete="off" placeholder="Type or choose, e.g. Main / Acc / Service">
                                <datalist id="product-type-options">
                                    @foreach($types as $t)
                                        <option value="{{ $t }}">
                                    @endforeach
                                </datalist>
                            </div>
                        </div>

                        <div class="col-md-6">
                            <div class="mb-3">
                                <label class="form-label">Unit <small class="text-muted">(optional)</small></label>
                                <input type="text" id="product-unit" class="form-control" list="product-unit-options" maxlength="50" autocomplete="off" placeholder="Type or choose, e.g. Unit / Pcs / Meter">
                                <datalist id="product-unit-options">
                                    @foreach($units as $u)
                                        <option value="{{ $u }}">
                                    @endforeach
                                </datalist>
                                <div class="form-text">Default unit when the product is selected in Configuration, Purchase Request, PO &amp; Direct Purchase.</div>
                            </div>
                        </div>

                        <div class="col-md-6">
                            <div class="mb-3">
                                <label class="form-label">Parameter</label>
                                <input type="text" id="product-parameter" class="form-control" placeholder="Parameter / specification">
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label class="form-label">Division</label>
                                <select id="product-division" class="form-select">
                                    <option value="">— Select Division —</option>
                                    @foreach($divisions as $division)
                                        <option value="{{ $division->id }}">{{ $division->division_name }}</option>
                                    @endforeach
                                </select>
                            </div>
                        </div>
                        @if($canInputPrice)

                        <div class="col-md-6">
                            <div class="mb-3">
                                <label class="form-label">Purchase Price</label>
                                <input type="text" inputmode="decimal" autocomplete="off" data-number="money" id="product-purchase-price" class="form-control" placeholder="0">
                                {{-- <div style="padding:9px 10px;background:var(--bg,#f8f9fa);border:1px dashed var(--card-border,#ced4da);border-radius:.35rem;font-size:12.5px;line-height:1.55">
                                    <i class="fa-solid fa-circle-info me-1" style="color:var(--accent)"></i>
                                    Harga jual dihitung otomatis dari <strong>harga beli</strong>:<br>
                                    &bull; IDR / base: harga beli &times; 2 (IDR)<br>
                                    &bull; Currency lain: harga beli &divide; 0.43 &times; kurs (IDR), dibulatkan ke atas kelipatan 500.000 (di bawah 10 juta) / 1.000.000.
                                </div> --}}
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label class="form-label">Currency</label>
                                <select id="product-currency" class="form-select">
                                    <option value="">— Default (Base) —</option>
                                    @foreach($currencies as $currency)
                                        <option value="{{ $currency->id }}">{{ $currency->name }}
                                            @if($currency->is_base) (Base) @endif</option>
                                    @endforeach
                                </select>
                                <div class="form-text">Leave empty to use the base currency.</div>
                            </div>
                        </div>
                        <div class="col-12 d-none" id="product-price-locked-note">
                            <div class="form-text mt-n2 mb-3" style="color:#92400e"><i class="fa fa-lock me-1"></i>Prices can only be changed for products of your division.</div>
                        </div>
                        @endif
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label class="form-label">Status <span style="color:var(--danger)">*</span></label>
                                <select id="product-status" class="form-select" required>
                                    <option value="Active">Active</option>
                                    <option value="Inactive">Inactive</option>
                                </select>
                            </div>
                        </div>

                        <div class="col-md-12">
                            <div class="mb-3">
                                <div class="form-check mt-4">
                                    <input class="form-check-input" type="checkbox" id="product-is-material">
                                    <label class="form-check-label" for="product-is-material">Material (counted by quantity)</label>
                                </div>
                                <div class="form-text" id="product-is-material-help">Unchecked = serialized item: stock is recorded per unit with a serial number. Cannot be changed while the product has stock.</div>
                            </div>
                        </div>
                        <div class="col-md-12">
                            <div class="mb-3">
                                <label class="form-label">Product Image</label>
                                <input type="file" id="product-image" class="form-control" accept="image/jpeg,image/png,image/jpg,image/gif,image/webp">
                                <div class="form-text">Max 2 MB. Format: jpeg, png, jpg, gif, webp.</div>
                                <div id="product-image-preview" class="mt-2"></div>
                            </div>
                        </div>
                        <div class="col-12">
                            <div class="mb-3">
                                <label class="form-label">Description</label>
                                <textarea id="product-description" class="form-control" rows="3" placeholder="Product description"></textarea>
                            </div>
                        </div>
                    </div>
                </form>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-danger btn-sm" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary btn-sm" id="btn-save-product">
                    <i class="fa fa-save me-1"></i> Save
                </button>
            </div>
        </div>
    </div>
</div>

{{-- Modal Import --}}
<div class="modal fade" id="importModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h6 class="modal-title">Import Products</h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="text-center mb-3">
                    <i class="fa fa-file-excel" style="font-size:40px;color:#217346"></i>
                    <p class="mt-2 mb-0" style="font-size:13px;color:var(--text-muted)">
                        Download the template, fill in the data, then upload the CSV file.
                        Rows with an existing code will be updated.
                    </p>
                    <a href="{{ route('product-management.template') }}" class="btn btn-sm btn-outline-success mt-2">
                        <i class="fa fa-download me-1"></i> Download Template (.xlsx)
                    </a>
                </div>
                <hr>
                <form id="import-form" enctype="multipart/form-data">
                    <div class="mb-3">
                        <label class="form-label" style="font-size:12px;font-weight:600">Select CSV File</label>
                        <input type="file" name="file" id="import-file" class="form-control" accept=".csv,.txt" required>
                        <small class="text-muted">Max 5MB. Format: CSV (Save As from Excel).</small>
                    </div>
                    <div id="import-result" style="display:none;font-size:13px;"></div>
                </form>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-danger btn-sm" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary btn-sm" id="btn-import">
                    <i class="fa fa-upload me-1"></i> Upload & Import
                </button>
            </div>
        </div>
    </div>
</div>

{{-- Modal Detail --}}
<div class="modal fade" id="productDetailModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header">
                <h6 class="modal-title">Product Details</h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="row g-4">
                    <div class="col-md-4 text-center">
                        <div id="pd-image-wrap" style="display:flex;justify-content:center;"></div>
                    </div>
                    <div class="col-md-8">
                        <table class="info-table w-100">
                            <tr>
                                <td>Product Name</td>
                                <td><strong id="pd-name">—</strong><div id="pd-name-note" style="display:none;font-size:11.5px;color:var(--text-muted)">Name not filled — taken from the description.</div></td>
                            </tr>
                            <tr>
                                <td>Code</td>
                                <td><code id="pd-code" style="color:var(--accent)">—</code></td>
                            </tr>
                            <tr>
                                <td>Brand</td>
                                <td id="pd-brand">—</td>
                            </tr>
                            <tr>
                                <td>Category</td>
                                <td id="pd-category">—</td>
                            </tr>
                            <tr>
                                <td>Type</td>
                                <td id="pd-type">—</td>
                            </tr>
                            <tr>
                                <td>Unit</td>
                                <td id="pd-unit">—</td>
                            </tr>
                            <tr>
                                <td>Stock type</td>
                                <td id="pd-is-material">—</td>
                            </tr>
                            <tr>
                                <td>Parameter</td>
                                <td id="pd-parameter">—</td>
                            </tr>
                            <tr>
                                <td>Division</td>
                                <td id="pd-division">—</td>
                            </tr>
                            @if($canViewPrice)
                            <tr>
                                <td>Purchase Price</td>
                                <td><strong id="pd-purchase-price">—</strong></td>
                            </tr>
                            @endif
                            @if($canViewSellingPrice)
                            <tr>
                                <td>Selling Price</td>
                                <td><strong id="pd-selling-price">—</strong><div id="pd-price-equivalent"></div></td>
                            </tr>
                            @endif
                            <tr>
                                <td>Status</td>
                                <td id="pd-status">—</td>
                            </tr>
                            <tr>
                                <td>Description</td>
                                <td id="pd-description">—</td>
                            </tr>
                            <tr>
                                <td>Created</td>
                                <td id="pd-created">—</td>
                            </tr>
                            <tr>
                                <td>Last Updated</td>
                                <td id="pd-updated">—</td>
                            </tr>
                        </table>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Close</button>
                @if($canUpdate)
                <button type="button" class="btn btn-primary btn-sm" id="btn-detail-edit">
                    <i class="fa-solid fa-pen me-1"></i> Edit
                </button>
                @endif
            </div>
        </div>
    </div>
</div>
@endpush

@section('scripts')
<script>
let productModalInstance = null;
const scopedDivisionId = {{ $scopedDivisionId ? (int) $scopedDivisionId : 'null' }};
let productDetailModalInstance = null;
let productTable = null;

const productEditUrl = '{{ route("product-management.edit", "__ID__") }}';
const productUpdateUrl = '{{ route("product-management.update", "__ID__") }}';
const productDeleteUrl = '{{ route("product-management.destroy", "__ID__") }}';
const productExportUrl = '{{ route("product-management.export") }}';

function productEsc(s) { return $('<div>').text(s == null ? '' : s).html().replace(/"/g, '&quot;'); }

function exportProducts() {
    var params = new URLSearchParams();

    if (productTable) {
        var search = productTable.search();
        if (search) params.set('search', search);
    }

    var category = $('#filter-category').val();
    var type = $('#filter-type').val();
    var division = $('#filter-division').val();
    var status = $('#filter-status').val();

    if (category) params.set('category', category);
    if (type) params.set('type', type);
    var stockKind = $('#filter-stock-kind').val();
    if (stockKind) params.set('stock_kind', stockKind);
    if (division) params.set('division_id', division);
    if (status) params.set('status', status);

    var qs = params.toString();
    window.open(productExportUrl + (qs ? '?' + qs : ''), '_blank');
}

function initProductTable() {
    if (productTable) {
        productTable.destroy();
    }

    productTable = $('#product-table').DataTable({
        processing: true,
        serverSide: true,
        ajax: {
            url: '{{ route("product-management.data") }}',
            data: function(d) {
                d.category = $('#filter-category').val();
                d.type = $('#filter-type').val();
                d.stock_kind = $('#filter-stock-kind').val();
                d.division_id = $('#filter-division').val();
                d.status = $('#filter-status').val();
            }
        },
        order: [[1, 'asc']],
        autoWidth: true,
        columnDefs: [
            { targets: '_all', className: 'no-ellipsis' }
        ],
        columns: [
            { data: 'DT_RowIndex', orderable: false, searchable: false, className: 'text-center', width: '48px' },
            {
                data: 'name_display', orderable: true, searchable: true, width: '26%',
                render: function(data, type, row) {
                    var img = row.image_url
                        ? '<img src="' + productEsc(row.image_url) + '" class="avatar-circle" alt="" style="background:transparent">'
                        : '<div class="avatar-circle">' + productEsc(row.initials) + '</div>';
                    // Nama kosong -> diambil dari deskripsi (ditandai lewat tooltip).
                    var tip = row.name_from_description ? ' title="Name taken from the description: ' + productEsc(data) + '"' : ' title="' + productEsc(data) + '"';
                    return '<div style="display:flex;align-items:center;gap:10px;min-width:0">' +
                        img +
                        '<div style="min-width:0">' +
                        '<strong style="color:var(--text-primary);font-weight:600;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;display:block"' + tip + '>' + productEsc(data) + '</strong>' +
                        '<code style="color:var(--accent);font-size:11px;display:block;overflow:hidden;text-overflow:ellipsis;white-space:nowrap">' + productEsc(row.code || '—') + '</code>' +
                        '</div>' +
                        '</div>';
                }
            },
            { data: 'brand', orderable: true, searchable: true, width: '12%',
                render: function(data) { return data || '<span style="color:var(--text-muted)">—</span>'; }
            },
            { data: 'category', orderable: true, searchable: true, width: '12%',
                render: function(data) { return data || '<span style="color:var(--text-muted)">—</span>'; }
            },
            { data: 'type', orderable: true, searchable: true, width: '8%',
                render: function(data) { return data || '<span style="color:var(--text-muted)">—</span>'; }
            },
            { data: 'unit', orderable: true, searchable: true, width: '6%',
                render: function(data) { return data ? $('<span>').text(data).html() : '<span style="color:var(--text-muted)">—</span>'; }
            },
            { data: 'division_name', orderable: false, searchable: true, width: '9%',
                render: function(data) { return data || '<span style="color:var(--text-muted)">—</span>'; }
            },
            @if($canViewPrice)
            { data: 'purchase_price_formatted', orderable: {{ $canManagePrice ? 'true' : 'false' }}, searchable: false, className: 'text-end', width: '13%',
                // Harga beli table = apa adanya di mata uang produk.
                render: function(data, type, row) {
                    if (data == null) return '<span style="color:var(--text-muted)">—</span>';
                    var cur = row.currency_name && row.currency_name !== '—' ? row.currency_name : (row.base_currency_symbol || 'Rp');
                    return cur + ' ' + data;
                }
            },
            @endif
            @if($canViewSellingPrice)
            { data: 'selling_price_formatted', orderable: true, searchable: false, className: 'text-end', width: '15%',
                // Harga jual table = hasil formulasi, selalu IDR (base).
                render: function(data, type, row) {
                    return '<strong>' + (row.base_currency_symbol || 'Rp') + ' ' + data + '</strong>';
                }
            },
            @endif
            { data: 'status', orderable: true, searchable: false, width: '9%',
                render: function(data) {
                    if (data === 'Active') {
                        return '<span class="status-badge status-active">Active</span>';
                    }
                    return '<span class="status-badge" style="background:var(--danger-soft);color:#7f1d1d;">Inactive</span>';
                }
            },
            {
                data: 'id', orderable: false, searchable: false, className: 'text-center', width: '10%',
                render: function(data, type, row) {
                    var btn = '<div class="d-flex justify-content-center gap-1">';
                    btn += '<button class="btn-icon" title="Detail" onclick="openDetailModal(' + data + ')"><i class="fa-solid fa-eye"></i></button>';
                    // IMS: edit/hapus hanya produk divisinya (row.can_manage dari server).
                    @if($canUpdate)
                    if (row.can_manage) btn += '<button class="btn-icon" title="Edit" onclick="openEditModal(' + data + ')"><i class="fa-solid fa-pen"></i></button>';
                    @endif
                    @if($canDelete)
                    if (row.can_manage) btn += '<button class="btn-icon danger" title="Delete" data-name="' + productEsc(row.name) + '" onclick="deleteProduct(' + data + ', this.dataset.name)"><i class="fa-solid fa-trash-can"></i></button>';
                    @endif
                    @if($scopedDivisionId && ($canUpdate || $canDelete))
                    if (!row.can_manage) btn += '<span class="btn-icon" style="opacity:.4;cursor:default" title="Product of another division — view only"><i class="fa-solid fa-lock"></i></span>';
                    @endif
                    btn += '</div>';
                    return btn;
                }
            }
        ]
    });
}

function resetProductForm() {
    document.getElementById('product-form').reset();
    document.getElementById('product-edit-id').value = '';
    document.getElementById('product-status').value = 'Active';
    $('#product-currency').val('');
    $('#product-image-preview').empty();
    $('#product-form .is-invalid').removeClass('is-invalid');
    setPriceEditable(true);
    // IMS: divisi produk selalu divisi user (server juga menimpa).
    if (scopedDivisionId) {
        $('#product-division').val(String(scopedDivisionId)).prop('disabled', true)
            .attr('title', 'Your products are always recorded under your division');
    }
}

function setPriceEditable(editable) {
    $('#product-purchase-price, #product-currency').prop('disabled', !editable);
    $('#product-price-locked-note').toggleClass('d-none', editable);
}

function showImagePreview(input) {
    var preview = $('#product-image-preview');
    preview.empty();

    if (input.files && input.files[0]) {
        var reader = new FileReader();
        reader.onload = function(e) {
            preview.html('<img src="' + e.target.result + '" style="max-width:120px;max-height:120px;border-radius:8px;border:1px solid var(--border);" alt="Preview">');
        };
        reader.readAsDataURL(input.files[0]);
    }
}

$('#product-image').on('change', function() {
    showImagePreview(this);
});

function openCreateModal() {
    resetProductForm();
    document.getElementById('productModalTitle').textContent = 'Add Product';
    if (!productModalInstance) {
        productModalInstance = new bootstrap.Modal(document.getElementById('productModal'));
    }
    productModalInstance.show();
}

function openEditModal(id) {
    resetProductForm();
    document.getElementById('productModalTitle').textContent = 'Edit Product';

    $.get(productEditUrl.replace('__ID__', id), function(res) {
        var p = res.data;
        $('#product-edit-id').val(p.id);
        $('#product-name').val(p.name || '');
        $('#product-code').val(p.code || '');
        $('#product-brand').val(p.brand || '');
        $('#product-category').val(p.category || '');
        $('#product-type').val(p.type || '');
        $('#product-unit').val(p.unit || '');
        $('#product-is-material').prop('checked', p.is_material === true || p.is_material === 1);
        $('#product-parameter').val(p.parameter || '');
        if (!scopedDivisionId) $('#product-division').val(p.division_id || '');
        setPriceEditable(p.can_edit_price !== false);
        $('#product-purchase-price').val(p.purchase_price ? Num.format(p.purchase_price, 2) : '');
        $('#product-currency').val(p.currency_id || '');
        $('#product-status').val(p.status || 'Active');
        $('#product-description').val(p.description || '');
        if (p.image_url) {
            $('#product-image-preview').html('<img src="' + p.image_url + '" style="max-width:120px;max-height:120px;border-radius:8px;border:1px solid var(--border);" alt="Preview">');
        }

        if (!productModalInstance) {
            productModalInstance = new bootstrap.Modal(document.getElementById('productModal'));
        }
        productModalInstance.show();
    }).fail(function(xhr) {
        toastr.error(xhr.responseJSON && xhr.responseJSON.message ? xhr.responseJSON.message : 'Failed to load the product.');
    });
}

function openDetailModal(id) {
    $.get(productEditUrl.replace('__ID__', id), function(res) {
        var p = res.data;

        $('#pd-name').text(p.display_name || '—');
        $('#pd-name-note').toggle(!!p.name_from_description);
        $('#pd-code').text(p.code || '—');
        $('#pd-brand').text(p.brand || '—');
        $('#pd-category').text(p.category || '—');
        $('#pd-type').text(p.type || '—');
        $('#pd-unit').text(p.unit || '—');
        $('#pd-is-material').text(p.is_material === true || p.is_material === 1 ? 'Material (by quantity)' : 'Serialized item (SN)');
        $('#pd-parameter').text(p.parameter || '—');
        $('#pd-division').text(p.division_name || '—');
        // Harga jual = hasil formulasi dari harga beli (selalu IDR). Harga beli
        // ditampilkan apa adanya di mata uang produk. Non-Admin: harga dikirim
        // null di server -> tampil '-'.
        function fmtPrice(v) { return v == null || v === '' ? null : v; }
        var sellingPrice = fmtPrice(p.selling_price_formula);
        var purchasePrice = fmtPrice(p.purchase_price);
        $('#pd-selling-price').text(sellingPrice == null ? '—'
            : (p.base_currency_symbol || p.base_currency_name || 'Rp') + ' ' + Number(sellingPrice).toLocaleString('en-US', { minimumFractionDigits: 0, maximumFractionDigits: 2 }));
        $('#pd-purchase-price').text(purchasePrice == null ? '—'
            : ((p.currency_symbol || p.currency_name || 'Rp') + ' ' + Number(purchasePrice).toLocaleString('en-US', { minimumFractionDigits: 0, maximumFractionDigits: 2 })));
        $('#pd-price-equivalent').empty();
        $('#pd-status').html(p.status === 'Active'
            ? '<span class="status-badge status-active">Active</span>'
            : '<span class="status-badge" style="background:var(--danger-soft);color:#7f1d1d;">Inactive</span>');
        $('#pd-description').html(
                $('<div>').text(p.description).html().replace(/\r?\n/g, '<br>')
        );
        $('#pd-created').text(p.created_at ? new Date(p.created_at).toLocaleString('id-ID') : '—');
        $('#pd-updated').text(p.updated_at ? new Date(p.updated_at).toLocaleString('id-ID') : '—');

        var wrap = $('#pd-image-wrap');
        wrap.empty();
        if (p.image_url) {
            wrap.html('<img src="' + p.image_url + '" style="max-width:180px;max-height:180px;border-radius:12px;border:1px solid var(--card-border);object-fit:cover;" alt="">');
        } else {
            var initials = (p.name || '?').substring(0, 2).toUpperCase();
            wrap.html('<div class="avatar-circle" style="width:120px;height:120px;font-size:36px;">' + initials + '</div>');
        }

        $('#btn-detail-edit').data('id', p.id);

        if (!productDetailModalInstance) {
            productDetailModalInstance = new bootstrap.Modal(document.getElementById('productDetailModal'));
        }
        productDetailModalInstance.show();
    }).fail(function(xhr) {
        toastr.error(xhr.responseJSON && xhr.responseJSON.message ? xhr.responseJSON.message : 'Failed to load the product details.');
    });
}

$('#btn-detail-edit').on('click', function() {
    var id = $(this).data('id');
    if (!id) {
        return;
    }
    productDetailModalInstance.hide();
    openEditModal(id);
});

$(document).on('click', '#btn-save-product', function() {
    var name = $('#product-name').val().trim();
    var code = $('#product-code').val().trim();
    var purchasePrice = Num.parseOrNull($('#product-purchase-price').val());
    if (purchasePrice === null) purchasePrice = '';
    var status = $('#product-status').val();

    if (!code) { toastr.error('The product code is required.'); $('#product-code').addClass('is-invalid'); return; }
    if (!status) { toastr.error('Status is required.'); return; }

    var id = $('#product-edit-id').val();
    var isEdit = !!id;

    var fd = new FormData();
    fd.append('name', name);
    fd.append('code', code);
    fd.append('brand', $('#product-brand').val().trim());
    fd.append('category', $('#product-category').val().trim());
    fd.append('type', $('#product-type').val().trim());
    fd.append('unit', $('#product-unit').val().trim());
    fd.append('is_material', $('#product-is-material').is(':checked') ? '1' : '0');
    fd.append('parameter', $('#product-parameter').val().trim());
    fd.append('division_id', $('#product-division').val());
    fd.append('description', $('#product-description').val().trim());
    @if($canInputPrice)
    // Harga terkunci (produk divisi lain) -> tidak dikirim, harga DB tetap.
    if (!$('#product-purchase-price').prop('disabled')) {
        fd.append('purchase_price', purchasePrice);
        fd.append('currency_id', $('#product-currency').val());
    }
    @endif
    fd.append('status', status);
    var imageFile = $('#product-image')[0].files[0];
    if (imageFile) {
        fd.append('image', imageFile);
    }

    var url = '{{ route("product-management.store") }}';
    if (isEdit) {
        url = productUpdateUrl.replace('__ID__', id);
        fd.append('_method', 'PUT');
    }

    $('#btn-save-product').prop('disabled', true).html('<i class="fa fa-spinner fa-spin me-1"></i> Saving...');

    $.ajax({
        url: url,
        method: 'POST',
        data: fd,
        processData: false,
        contentType: false,
        dataType: 'json',
        headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}' }
    }).done(function(res) {
        toastr.success(res.message || 'Product saved.');
        productModalInstance.hide();
        productTable.ajax.reload();
    }).fail(function(xhr) {
        var msg = 'An error occurred while saving.';
        if (xhr.responseJSON) {
            if (xhr.responseJSON.errors) {
                var firstKey = Object.keys(xhr.responseJSON.errors)[0];
                msg = xhr.responseJSON.errors[firstKey][0];
                var fieldMap = {
                    code: 'product-code',
                    purchase_price: 'product-purchase-price',
                    currency_id: 'product-currency',
                    status: 'product-status',
                    name: 'product-name',
                    brand: 'product-brand',
                    category: 'product-category',
                    type: 'product-type',
                    unit: 'product-unit',
                    is_material: 'product-is-material',
                    parameter: 'product-parameter',
                    division_id: 'product-division',
                    image: 'product-image',
                    description: 'product-description'
                };
                $('#product-form .is-invalid').removeClass('is-invalid');
                var target = fieldMap[firstKey] || firstKey;
                $('#' + target).addClass('is-invalid');
            } else if (xhr.responseJSON.message) {
                msg = xhr.responseJSON.message;
            }
        }
        toastr.error(msg);
    }).always(function() {
        $('#btn-save-product').prop('disabled', false).html('<i class="fa fa-save me-1"></i> Save');
    });
});

function deleteProduct(id, name) {
    Swal.fire({
        title: 'Delete Product?',
        text: 'Product "' + name + '" will be permanently deleted.',
        icon: 'warning',
        showCancelButton: true,
        confirmButtonText: 'Yes, Delete',
        cancelButtonText: 'Cancel'
    }).then(function(result) {
        if (!result.isConfirmed) {
            return;
        }
        $.ajax({
            url: productDeleteUrl.replace('__ID__', id),
            method: 'DELETE',
            headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}' }
        }).done(function(res) {
            toastr.success(res.message || 'Product deleted.');
            productTable.ajax.reload();
        }).fail(function(xhr) {
            toastr.error(xhr.responseJSON && xhr.responseJSON.message ? xhr.responseJSON.message : 'Failed to delete.');
        });
    });
}

let importModalInstance = null;

function openImportModal() {
    document.getElementById('import-form').reset();
    document.getElementById('import-result').style.display = 'none';
    document.getElementById('import-result').innerHTML = '';
    if (!importModalInstance) {
        importModalInstance = new bootstrap.Modal(document.getElementById('importModal'));
    }
    importModalInstance.show();
}

$(document).on('click', '#btn-import', function() {
    const $btn = $(this);
    const fileInput = document.getElementById('import-file');
    const file = fileInput.files[0];

    if (!file) {
        toastr.error('Select a CSV file first.');
        return;
    }

    const formData = new FormData();
    formData.append('file', file);
    formData.append('_token', '{{ csrf_token() }}');

    $btn.prop('disabled', true).html('<i class="fa fa-spinner fa-spin me-1"></i> Importing...');

    $.ajax({
        url: '{{ route("product-management.import") }}',
        type: 'POST',
        data: formData,
        processData: false,
        contentType: false,
        success: function(res) {
            $btn.prop('disabled', false).html('<i class="fa fa-upload me-1"></i> Upload & Import');

            const resultDiv = document.getElementById('import-result');
            resultDiv.style.display = 'block';

            let html = '<div class="alert alert-success py-2 mb-2">' + res.message + '</div>';
            if (res.result && res.result.errors && res.result.errors.length > 0) {
                html += '<div class="alert alert-warning py-2"><strong>Detail error:</strong><br>' +
                    res.result.errors.map(function(e) { return '&bull; ' + e; }).join('<br>') +
                    '</div>';
            }
            resultDiv.innerHTML = html;

            if (productTable) productTable.ajax.reload(null, false);
        },
        error: function(xhr) {
            $btn.prop('disabled', false).html('<i class="fa fa-upload me-1"></i> Upload & Import');
            var msg = xhr.responseJSON?.message || 'Failed to import the file.';
            toastr.error(msg);
        }
    });
});

$(document).ready(function() {
    initProductTable();

    if ($('#filter-category').length && window.jQuery.fn.select2) {
        $('#filter-category').select2({
            width: '250px',
            placeholder: 'All Categories',
            allowClear: true
        });
    }

    // Auto open edit modal ketika datang dari halaman detail (?edit=ID)
    var editParam = new URLSearchParams(window.location.search).get('edit');
    if (editParam) {
        openEditModal(editParam);
    }
});
</script>
@endsection
