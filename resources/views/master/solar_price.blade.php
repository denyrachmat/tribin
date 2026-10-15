<div class="d-flex justify-content-between flex-wrap flex-md-nowrap align-items-center pt-3 pb-2 mb-3 border-bottom">
    <h1 class="h2">Solar Price Master</h1>
    <div class="btn-toolbar mb-2 mb-md-0">
        <div class="btn-group btn-group-sm">
            <button type="button" class="btn btn-outline-primary" id="btnNew" onclick="btnNewOnclick(this)"><i class="fas fa-file"></i></button>
            <button type="button" class="btn btn-outline-primary" id="btnSave" onclick="btnSaveOnclick(this)"><i class="fas fa-save"></i></button>
            <button type="button" class="btn btn-outline-primary" id="btnImport" onclick="btnShowImportDataModal()" title="Import"><i class="fas fa-file-import"></i></button>
            <button type="button" class="btn btn-outline-primary" id="btnList" onclick="btnShowListModal()" title="List"><i class="fas fa-search"></i></button>
        </div>
    </div>
</div>
<form id="solar-form">
    <div class="row">
        <div class="col mb-1" id="div-alert">
        </div>
    </div>
    <div class="row">
        <div class="col-md-6 mb-1">
            <div class="input-group input-group-sm mb-1">
                <span class="input-group-text">Supplier</span>
                <select id="SupplierType" class="form-select">
                    @foreach ($supplierTypes as $t)
                    <option value="{{ $t }}">{{ $t }}</option>
                    @endforeach
                </select>
            </div>
        </div>
        <div class="col-md-6 mb-1">
            <div class="input-group input-group-sm mb-1">
                <span class="input-group-text">Rate / Liter (Rp)</span>
                <input type="number" step="0.01" min="0" id="RatePerLiter" class="form-control">
            </div>
        </div>
    </div>
    <input type="hidden" id="solarInputMode" value="0">
</form>
<!-- Modal -->
<div class="modal fade" id="solarModal" tabindex="-1">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h1 class="modal-title fs-5" id="exampleModalLabel">List</h1>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="container-fluid">
                    <div class="row">
                        <div class="col">
                            <div class="table-responsive" id="solarTabelContainer">
                                <table id="solarTabel" class="table table-sm table-striped table-bordered table-hover">
                                    <thead class="table-light">
                                        <tr>
                                            <th>Supplier</th>
                                            <th>Rate / liter</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
<div class="modal fade" id="itemImportModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h1 class="modal-title fs-5" id="exampleModalLabel">Import Data Master</h1>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="container-fluid">
                    <div class="row">
                        <div class="col mb-1" id="div-alert-import">
                        </div>
                    </div>
                    <div class="row">
                        <div class="col mb-1">
                            <div class="input-group input-group-sm mb-1">
                                <span class="input-group-text">Source</span>
                                <select id="fromConnection" class="form-select">
                                    @foreach ($companies as $r)
                                    <option value="{{$r->connection}}">{{$r->name}}</option>
                                    @endforeach
                                </select>
                            </div>

                        </div>
                    </div>
                    <div class="row">
                        <div class="col mb-1">
                            <div class="input-group input-group-sm mb-1">
                                <span class="input-group-text">Destination</span>
                                <select class="form-select" disabled>
                                    @foreach ($CurrentCompanies as $r)
                                    <option value="{{$r->connection}}">{{$r->name}}</option>
                                    @endforeach
                                </select>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button class="btn btn-primary" onclick="importDatasCompany(this)">Import</button>
            </div>
        </div>
    </div>
</div>
<script>
    function btnNewOnclick() {
        SupplierType.value = 'SPBU'
        SupplierType.disabled = false
        RatePerLiter.value = ''
        RatePerLiter.focus()
        solarInputMode.value = 0
    }

    function btnSaveOnclick(pthis) {
        if (RatePerLiter.value.trim().length <= 0) {
            RatePerLiter.focus()
            alertify.warning(`Rate per liter is required`)
            return
        }
        const data = {
            MSLR_SUPPLIER_TYPE: SupplierType.value,
            MSLR_RATE_PER_LITER: RatePerLiter.value.trim(),
            _token: '{{ csrf_token() }}',
        }
        const isUpdate = solarInputMode.value === '1'
        if (!confirm(isUpdate ? `Are you sure want to update ?` : `Are you sure ?`)) {
            return
        }
        pthis.innerHTML = `Please wait...`
        pthis.disabled = true
        $.ajax({
            type: isUpdate ? "put" : "post",
            url: isUpdate ? `solar-price/${btoa(SupplierType.value)}` : "solar-price",
            data: data,
            dataType: "json",
            success: function(response) {
                pthis.innerHTML = `<i class="fas fa-save"></i>`
                alertify.success(response.msg)
                pthis.disabled = false
                document.getElementById('div-alert').innerHTML = ''
            },
            error: function(xhr, xopt, xthrow) {
                const respon = Object.keys(xhr.responseJSON || {})
                const div_alert = document.getElementById('div-alert')
                let msg = ''
                for (const item of respon) {
                    msg += `<p>${xhr.responseJSON[item]}</p>`
                }
                div_alert.innerHTML = `<div class="alert alert-warning alert-dismissible fade show" role="alert">
                ${msg || xthrow}
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                </div>`
                pthis.innerHTML = `<i class="fas fa-save"></i>`
                alertify.warning(xthrow);
                pthis.disabled = false
            }
        });
    }

    function btnShowListModal() {
        const myModal = new bootstrap.Modal(document.getElementById('solarModal'), {})
        myModal.show()
        loadSolarList()
    }

    function loadSolarList() {
        solarTabel.getElementsByTagName('tbody')[0].innerHTML = `<tr><td colspan="2">Please wait</td></tr>`
        $.ajax({
            type: "GET",
            url: "solar-price",
            dataType: "json",
            success: function(response) {
                let myContainer = document.getElementById("solarTabelContainer");
                let myfrag = document.createDocumentFragment();
                let cln = solarTabel.cloneNode(true);
                myfrag.appendChild(cln);
                let myTable = myfrag.getElementById("solarTabel");
                let myTableBody = myTable.getElementsByTagName("tbody")[0];
                myTableBody.innerHTML = ''
                response.data.forEach((arrayItem) => {
                    newrow = myTableBody.insertRow(-1)
                    newcell = newrow.insertCell(0)
                    newcell.innerHTML = arrayItem['MSLR_SUPPLIER_TYPE']
                    newcell.style.cssText = 'cursor:pointer'
                    newcell.onclick = () => {
                        $('#solarModal').modal('hide')
                        solarInputMode.value = 1
                        SupplierType.value = arrayItem['MSLR_SUPPLIER_TYPE']
                        RatePerLiter.value = arrayItem['MSLR_RATE_PER_LITER']
                        SupplierType.disabled = true
                    }
                    newcell = newrow.insertCell(1)
                    newcell.innerHTML = arrayItem['MSLR_RATE_PER_LITER']
                })
                myContainer.innerHTML = ''
                myContainer.appendChild(myfrag)
            },
            error: function(xhr, xopt, xthrow) {
                alertify.warning(xthrow);
                solarTabel.getElementsByTagName("tbody")[0].innerHTML = `<tr><td colspan="2">Please try again</td></tr>`
            }
        });
    }

    function btnShowImportDataModal() {
        const myModal = new bootstrap.Modal(document.getElementById('itemImportModal'), {})
        myModal.show()
    }

    function importDatasCompany(pthis) {
        if (!confirm('Are you sure ?')) {
            return
        }
        pthis.disabled = true
        pthis.innerHTML = `Please wait...`
        $.ajax({
            type: "POST",
            url: "solar-price/import",
            data: {
                fromConnection: fromConnection.value,
                _token: '{{ csrf_token() }}',
            },
            dataType: "json",
            success: function(response) {
                pthis.disabled = false
                pthis.innerHTML = `Import`
                alert(response.message)
            },
            error: function(xhr, xopt, xthrow) {
                const respon = Object.keys(xhr.responseJSON || {})
                const div_alert = document.getElementById('div-alert-import')
                let msg = ''
                for (const item of respon) {
                    msg += `<p>${xhr.responseJSON[item]}</p>`
                }
                div_alert.innerHTML = `<div class="alert alert-warning alert-dismissible fade show" role="alert">
                ${msg || xthrow}
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                </div>`
                pthis.innerHTML = `<i class="fas fa-save"></i>`
                alertify.warning(xthrow);
                pthis.disabled = false
            }
        });
    }

    // The list lives behind the search icon in the toolbar (btnList).
</script>
