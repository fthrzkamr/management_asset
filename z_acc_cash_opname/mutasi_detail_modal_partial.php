<!-- Modal Rincian Mutasi Rekening (Read-Only Cabang) -->
<div class="modal fade" id="modalMutasiDetail" tabindex="-1" role="dialog" aria-labelledby="modalMutasiDetailTitle" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable" role="document">
        <div class="modal-content" style="border-radius:12px; overflow:hidden;">
            <div class="modal-header bg-white border-bottom py-3">
                <div>
                    <h5 class="modal-title font-weight-bold text-dark mb-0" id="modalMutasiDetailTitle">
                        <i class="fas fa-file-invoice-dollar text-primary mr-2"></i>
                        <span id="mdModalTitleText">Rincian Mutasi Rekening</span>
                    </h5>
                    <small class="text-muted" id="mdModalSubtitle">Memuat data mutasi...</small>
                </div>
                <button type="button" class="close" data-dismiss="modal" aria-label="Tutup">
                    <span aria-hidden="true">&times;</span>
                </button>
            </div>
            <div class="modal-body bg-light p-3">
                <div id="mdLoadingBox" class="text-center py-5 text-muted">
                    <i class="fas fa-spinner fa-spin fa-2x mb-2 text-primary"></i>
                    <div>Memuat rincian transaksi mutasi...</div>
                </div>

                <div id="mdErrorBox" class="alert alert-danger mb-0" style="display:none;"></div>

                <div id="mdContentBox" style="display:none;">
                    <!-- Info Header -->
                    <div class="bg-white border rounded p-3 mb-3">
                        <div class="row small">
                            <div class="col-md-6">
                                <div><strong>Akun Kas / COA:</strong> <span id="mdAkun" class="text-primary font-weight-bold">-</span></div>
                                <div><strong>Bank / Rekening:</strong> <span id="mdBankRek">-</span></div>
                                <div><strong>Peruntukan:</strong> <span id="mdPeruntukan">-</span></div>
                            </div>
                            <div class="col-md-6 mt-2 mt-md-0">
                                <div><strong>Rentang Periode:</strong> <span id="mdPeriode" class="font-weight-bold">-</span></div>
                                <div><strong>Atas Nama:</strong> <span id="mdAtasNama">-</span></div>
                                <div><strong>Diupload Oleh:</strong> <span id="mdUploader">-</span></div>
                            </div>
                        </div>
                    </div>

                    <!-- Ringkasan Nominal -->
                    <div class="row mb-3">
                        <div class="col-md-3 col-6 mb-2 mb-md-0">
                            <div class="bg-white border rounded p-2 px-3">
                                <div class="text-muted font-weight-bold" style="font-size:11px;">JUMLAH BARIS</div>
                                <div class="font-weight-bold text-dark" style="font-size:16px;" id="mdStatRows">0</div>
                            </div>
                        </div>
                        <div class="col-md-3 col-6 mb-2 mb-md-0">
                            <div class="bg-white border rounded p-2 px-3">
                                <div class="text-muted font-weight-bold" style="font-size:11px;">TOTAL UANG MASUK</div>
                                <div class="font-weight-bold text-success" style="font-size:16px;" id="mdStatMasuk">Rp 0</div>
                            </div>
                        </div>
                        <div class="col-md-3 col-6">
                            <div class="bg-white border rounded p-2 px-3">
                                <div class="text-muted font-weight-bold" style="font-size:11px;">TOTAL UANG KELUAR</div>
                                <div class="font-weight-bold text-danger" style="font-size:16px;" id="mdStatKeluar">Rp 0</div>
                            </div>
                        </div>
                        <div class="col-md-3 col-6">
                            <div class="bg-white border rounded p-2 px-3">
                                <div class="text-muted font-weight-bold" style="font-size:11px;">SALDO AKHIR</div>
                                <div class="font-weight-bold text-primary" style="font-size:16px;" id="mdStatSaldo">Rp 0</div>
                            </div>
                        </div>
                    </div>

                    <!-- Filter & Tabel -->
                    <div class="bg-white border rounded p-3">
                        <div class="row align-items-center mb-2">
                            <div class="col-sm-5 mb-2 mb-sm-0 d-flex align-items-center">
                                <span class="small font-weight-bold text-muted mr-2">Tampilkan</span>
                                <select id="mdPageSize" class="form-control form-control-sm" style="width:85px;" onchange="mdRenderPage(1)">
                                    <option value="25" selected>25</option>
                                    <option value="50">50</option>
                                    <option value="100">100</option>
                                    <option value="0">Semua</option>
                                </select>
                                <span class="small font-weight-bold text-muted ml-2">baris</span>
                            </div>
                            <div class="col-sm-7">
                                <input type="text" id="mdSearchInput" class="form-control form-control-sm" placeholder="Cari tanggal, keterangan, bulan, atau nominal..." oninput="mdApplyFilter()">
                            </div>
                        </div>

                        <div class="table-responsive" style="max-height:420px; overflow-y:auto;">
                            <table class="table table-sm table-bordered table-hover mb-0" style="font-size:12.5px;">
                                <thead style="position:sticky; top:0; z-index:2;">
                                    <tr>
                                        <th class="text-center text-white" style="background:#1e3a8a; width:6%;">NO</th>
                                        <th class="text-center" style="background:#dcfce7; color:#14532d; width:11%;">TANGGAL</th>
                                        <th class="text-right" style="background:#dcfce7; color:#14532d; width:14%;">UANG MASUK</th>
                                        <th class="text-right" style="background:#dcfce7; color:#14532d; width:14%;">UANG KELUAR</th>
                                        <th class="text-right" style="background:#ffedd5; color:#7c2d12; width:15%;">SALDO BANK</th>
                                        <th style="background:#dcfce7; color:#14532d; width:30%;">KETERANGAN</th>
                                        <th class="text-center" style="background:#ffedd5; color:#7c2d12; width:10%;">BULAN</th>
                                    </tr>
                                </thead>
                                <tbody id="mdTableBody"></tbody>
                            </table>
                        </div>

                        <div class="d-flex flex-wrap justify-content-between align-items-center mt-2 pt-2 border-top small">
                            <div class="text-muted" id="mdPageInfo">Menampilkan 0 baris</div>
                            <nav>
                                <ul class="pagination pagination-sm mb-0" id="mdPagination"></ul>
                            </nav>
                        </div>
                    </div>
                </div>
            </div>
            <div class="modal-footer bg-white py-2">
                <button type="button" class="btn btn-secondary btn-sm font-weight-bold" data-dismiss="modal">Tutup</button>
            </div>
        </div>
    </div>
</div>

<script>
var _mdAllRows = [];
var _mdFilteredRows = [];
var _mdPosisiDetailId = 0;
var _mdCurrPage = 1;

function mdFmtMoney(val) {
    var num = parseFloat(val) || 0;
    var hasDec = Math.abs(num - Math.round(num)) > 0.001;
    return new Intl.NumberFormat('id-ID', {
        minimumFractionDigits: hasDec ? 2 : 0,
        maximumFractionDigits: hasDec ? 2 : 0
    }).format(num);
}

function mdEsc(str) {
    return String(str || '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;');
}

function openMutasiDetailModal(idUpload, tanggalOpname) {
    idUpload = parseInt(idUpload, 10) || 0;
    if (idUpload <= 0) return;

    document.getElementById('mdLoadingBox').style.display = 'block';
    document.getElementById('mdErrorBox').style.display = 'none';
    document.getElementById('mdContentBox').style.display = 'none';
    document.getElementById('mdModalTitleText').textContent = 'Rincian Mutasi Rekening';
    document.getElementById('mdModalSubtitle').textContent = 'Memuat data mutasi...';
    document.getElementById('mdSearchInput').value = '';

    $('#modalMutasiDetail').modal('show');

    $.getJSON('get_mutasi_detail.php', { id_upload: idUpload, tanggal: tanggalOpname || '' }, function(resp) {
        document.getElementById('mdLoadingBox').style.display = 'none';
        if (!resp || !resp.success) {
            var err = document.getElementById('mdErrorBox');
            err.textContent = (resp && resp.message) ? resp.message : 'Gagal memuat rincian mutasi.';
            err.style.display = 'block';
            return;
        }

        var h = resp.header;
        _mdPosisiDetailId = parseInt(resp.posisi_id_detail, 10) || 0;
        _mdAllRows = resp.details || [];

        document.getElementById('mdModalTitleText').textContent = h.judul_mutasi + ' (' + h.no_upload + ')';
        document.getElementById('mdModalSubtitle').textContent = h.akun_lbl + ' | ' + h.periode_awal + ' s/d ' + h.periode_akhir;
        document.getElementById('mdAkun').textContent = h.akun_lbl;
        document.getElementById('mdBankRek').textContent = h.nama_bank + ' — ' + h.nomor_rekening + (h.cabang_bank && h.cabang_bank !== '—' ? ' (' + h.cabang_bank + ')' : '');
        document.getElementById('mdPeruntukan').textContent = h.peruntukan;
        document.getElementById('mdPeriode').textContent = h.periode_awal + ' s/d ' + h.periode_akhir;
        document.getElementById('mdAtasNama').textContent = h.atas_nama;
        document.getElementById('mdUploader').textContent = h.nama_uploader + ' (' + h.created_at + ')';

        document.getElementById('mdStatRows').textContent = new Intl.NumberFormat('id-ID').format(h.total_rows);
        document.getElementById('mdStatMasuk').textContent = 'Rp ' + mdFmtMoney(h.total_masuk);
        document.getElementById('mdStatKeluar').textContent = 'Rp ' + mdFmtMoney(h.total_keluar);
        document.getElementById('mdStatSaldo').textContent = 'Rp ' + mdFmtMoney(h.saldo_akhir);

        document.getElementById('mdContentBox').style.display = 'block';
        mdApplyFilter();
    }).fail(function(xhr) {
        document.getElementById('mdLoadingBox').style.display = 'none';
        var err = document.getElementById('mdErrorBox');
        err.textContent = (xhr.responseJSON && xhr.responseJSON.message) ? xhr.responseJSON.message : 'Terjadi kesalahan saat memuat rincian mutasi.';
        err.style.display = 'block';
    });
}

function mdApplyFilter() {
    var q = (document.getElementById('mdSearchInput').value || '').trim().toLowerCase();
    if (!q) {
        _mdFilteredRows = _mdAllRows.slice();
    } else {
        _mdFilteredRows = _mdAllRows.filter(function(r) {
            return String(r.no_urut).indexOf(q) !== -1
                || r.tgl_disp.toLowerCase().indexOf(q) !== -1
                || r.keterangan.toLowerCase().indexOf(q) !== -1
                || r.bulan.toLowerCase().indexOf(q) !== -1
                || mdFmtMoney(r.uang_masuk).toLowerCase().indexOf(q) !== -1
                || mdFmtMoney(r.uang_keluar).toLowerCase().indexOf(q) !== -1
                || mdFmtMoney(r.saldo_bank).toLowerCase().indexOf(q) !== -1;
        });
    }
    mdRenderPage(1);
}

function mdRenderPage(page) {
    var pageSize = parseInt(document.getElementById('mdPageSize').value, 10) || 0;
    var total = _mdFilteredRows.length;
    var totalPages = pageSize > 0 ? Math.max(1, Math.ceil(total / pageSize)) : 1;
    _mdCurrPage = Math.min(Math.max(1, page), totalPages);

    var startIdx = pageSize > 0 ? (_mdCurrPage - 1) * pageSize : 0;
    var endIdx = pageSize > 0 ? Math.min(startIdx + pageSize, total) : total;
    var slice = _mdFilteredRows.slice(startIdx, endIdx);

    var tbody = document.getElementById('mdTableBody');
    if (slice.length === 0) {
        tbody.innerHTML = '<tr><td colspan="7" class="text-center py-4 text-muted">Tidak ada data transaksi mutasi yang cocok.</td></tr>';
    } else {
        var html = '';
        slice.forEach(function(r) {
            var isPos = (_mdPosisiDetailId > 0 && r.id_detail === _mdPosisiDetailId);
            var rowCls = isPos ? 'table-success font-weight-bold' : '';
            var posBadge = isPos ? ' <span class="badge badge-success ml-1">Posisi Saldo Opname</span>' : '';
            var masukTxt = r.uang_masuk > 0 ? mdFmtMoney(r.uang_masuk) : '0';
            var keluarTxt = r.uang_keluar > 0 ? mdFmtMoney(r.uang_keluar) : '0';
            html += '<tr class="' + rowCls + '">' +
                '<td class="text-center font-weight-bold">' + r.no_urut + '</td>' +
                '<td class="text-center" style="white-space:nowrap;">' + mdEsc(r.tgl_disp) + '</td>' +
                '<td class="text-right font-weight-bold ' + (r.uang_masuk > 0 ? 'text-success' : 'text-muted') + '" style="white-space:nowrap;">' + masukTxt + '</td>' +
                '<td class="text-right font-weight-bold ' + (r.uang_keluar > 0 ? 'text-danger' : 'text-muted') + '" style="white-space:nowrap;">' + keluarTxt + '</td>' +
                '<td class="text-right font-weight-bold text-dark" style="white-space:nowrap;">' + mdFmtMoney(r.saldo_bank) + '</td>' +
                '<td>' + mdEsc(r.keterangan) + posBadge + '</td>' +
                '<td class="text-center">' + mdEsc(r.bulan) + '</td>' +
            '</tr>';
        });
        tbody.innerHTML = html;
    }

    document.getElementById('mdPageInfo').textContent = total === 0
        ? 'Menampilkan 0 baris'
        : ('Menampilkan ' + (startIdx + 1) + ' – ' + endIdx + ' dari ' + total + ' transaksi');

    var pagEl = document.getElementById('mdPagination');
    if (totalPages <= 1) {
        pagEl.innerHTML = '';
        return;
    }
    var pagHtml = '';
    pagHtml += '<li class="page-item ' + (_mdCurrPage <= 1 ? 'disabled' : '') + '"><a class="page-link" href="#" onclick="mdRenderPage(' + (_mdCurrPage - 1) + ');return false;">&laquo;</a></li>';
    var startP = Math.max(1, _mdCurrPage - 2);
    var endP = Math.min(totalPages, _mdCurrPage + 2);
    for (var p = startP; p <= endP; p++) {
        pagHtml += '<li class="page-item ' + (p === _mdCurrPage ? 'active' : '') + '"><a class="page-link" href="#" onclick="mdRenderPage(' + p + ');return false;">' + p + '</a></li>';
    }
    pagHtml += '<li class="page-item ' + (_mdCurrPage >= totalPages ? 'disabled' : '') + '"><a class="page-link" href="#" onclick="mdRenderPage(' + (_mdCurrPage + 1) + ');return false;">&raquo;</a></li>';
    pagEl.innerHTML = pagHtml;
}
</script>
