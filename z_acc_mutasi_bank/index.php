<?php
require_once __DIR__ . '/../dist/config/config.php';
require_once __DIR__ . '/../dist/config/auth_helper.php';
require_once __DIR__ . '/../dist/config/acc_helper.php';

$auth = new AuthHelper($conn);
if (!$auth->isLoggedIn()) {
    header("Location: ../login.php");
    exit();
}
$auth->requirePermission('acc_mutasi_bank', 'read');

init_acc_fase3_db($conn);

$user_id  = (int)$_SESSION['id_user'];
$is_admin = $auth->isSuperAdmin();

function mutasi_fmt_money($val): string {
    $v = (float)$val;
    return (abs($v - round($v)) > 0.001) ? number_format($v, 2, ',', '.') : number_format($v, 0, ',', '.');
}

// Pilihan Akun Kas / Bank dari Master COA (acc_coa)
$coa_kas_list = [];
$coa_q = mysqli_query($conn, "
    SELECT id_coa, kode_akun, nama_akun
    FROM acc_coa
    WHERE status = 'Aktif'
      AND is_header = 0
      AND (kode_akun LIKE '1101%' OR kode_akun LIKE '1102%' OR parent_kode IN ('1101', '1102'))
    ORDER BY kode_akun ASC
");
if ($coa_q) {
    while ($c = mysqli_fetch_assoc($coa_q)) {
        $coa_kas_list[] = $c;
    }
}

$filter_coa    = isset($_GET['id_coa']) ? (int)$_GET['id_coa'] : 0;
$filter_start  = trim($_GET['start_date'] ?? '');
$filter_end    = trim($_GET['end_date'] ?? '');

$where = ["1=1"];
if ($filter_coa > 0) {
    $where[] = "mu.id_coa = $filter_coa";
}
if ($filter_start !== '') {
    $s_esc = mysqli_real_escape_string($conn, $filter_start);
    $where[] = "mu.periode_akhir >= '$s_esc'";
}
if ($filter_end !== '') {
    $e_esc = mysqli_real_escape_string($conn, $filter_end);
    $where[] = "mu.periode_awal <= '$e_esc'";
}
$where_sql = implode(' AND ', $where);

$upload_rows = [];
$up_q = mysqli_query($conn, "
    SELECT mu.*, u.nama_user AS nama_uploader, coa.kode_akun AS coa_kode, coa.nama_akun AS coa_nama,
           mb.budget_name, mb.period_month AS budget_period_month, mb.period_year AS budget_period_year, mb.total_allocation AS budget_total_allocation
    FROM acc_mutasi_upload mu
    LEFT JOIN user_dfm u ON mu.created_by = u.id_user
    LEFT JOIN acc_coa coa ON mu.id_coa = coa.id_coa
    LEFT JOIN ppx_monthly_budget mb ON mu.id_budget = mb.id_budget
    WHERE $where_sql
    ORDER BY mu.created_at DESC, mu.id_upload DESC
");
if ($up_q) {
    while ($r = mysqli_fetch_assoc($up_q)) {
        $upload_rows[] = $r;
    }
}

$budget_options = [];
$bgt_q = mysqli_query($conn, "
    SELECT mb.id_budget, mb.budget_name, mb.period_month, mb.period_year, mb.total_allocation, mb.status,
           COALESCE(mc.nama_cabang, '') AS nama_cabang
    FROM ppx_monthly_budget mb
    JOIN user_dfm u ON mb.created_by = u.id_user
    LEFT JOIN master_cabang mc ON u.id_cabang = mc.id_cabang
    WHERE mb.status NOT IN ('Draft', 'Rejected')
    ORDER BY (mb.status = 'Active') DESC, mb.period_year DESC, mb.period_month DESC, mb.id_budget DESC
    LIMIT 100
");
if ($bgt_q) {
    while ($b = mysqli_fetch_assoc($bgt_q)) {
        $budget_options[] = $b;
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Upload Mutasi Rekening – Accounting PT DFM</title>
    <link rel="icon" href="../assets/img/dua.png" type="image/png">
    <?php
    $layout_dir = realpath(__DIR__ . '/../layouts');
    if ($layout_dir && file_exists($layout_dir . '/header_css.php')) include $layout_dir . '/header_css.php';
    ?>
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <style>
        .table-mutasi th { background: #f8fafc; font-size: 12.5px; font-weight: 700; color: #334155; white-space: nowrap; }
        .table-mutasi td { font-size: 13px; vertical-align: middle; }
        .drop-zone-mut {
            border: 2px dashed #cbd5e1; border-radius: 10px; background: #f8fafc;
            padding: 20px; text-align: center; cursor: pointer; transition: all .2s;
        }
        .drop-zone-mut:hover { background: #eff6ff; border-color: #3b82f6; }
    </style>
</head>
<body>
<div class="main-wrapper">
    <?php if ($layout_dir && file_exists($layout_dir . '/navbar.php')) include $layout_dir . '/navbar.php'; ?>

    <div class="page-wrapper">
        <div class="content container-fluid">
            <!-- Header -->
            <div class="page-header mb-4">
                <div class="row align-items-center">
                    <div class="col-sm-7">
                        <h3 class="page-title text-dark font-weight-bold">
                            <i class="fas fa-file-excel text-success mr-2"></i> Upload Mutasi Rekening
                        </h3>
                        <ul class="breadcrumb bg-transparent p-0 mb-0">
                            <li class="breadcrumb-item"><a href="../index.php">Dashboard</a></li>
                            <li class="breadcrumb-item active">Akuntansi</li>
                            <li class="breadcrumb-item active">Mutasi Rekening</li>
                        </ul>
                    </div>
                    <div class="col-sm-5 text-right">
                        <?php if ($auth->hasPermission('acc_mutasi_bank', 'create')): ?>
                        <button type="button" class="btn btn-primary font-weight-bold shadow-sm" data-toggle="modal" data-target="#modalUploadMutasi">
                            <i class="fas fa-upload mr-1"></i> Upload Mutasi Rekening
                        </button>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <!-- Flash Alert -->
            <?php if (isset($_SESSION['success'])): ?>
                <div class="alert alert-success alert-dismissible fade show" role="alert">
                    <i class="fas fa-check-circle mr-1"></i> <?= htmlspecialchars($_SESSION['success']) ?>
                    <button type="button" class="close" data-dismiss="alert">&times;</button>
                </div>
                <?php unset($_SESSION['success']); ?>
            <?php endif; ?>
            <?php if (isset($_SESSION['error'])): ?>
                <div class="alert alert-danger alert-dismissible fade show" role="alert">
                    <i class="fas fa-exclamation-triangle mr-1"></i> <?= htmlspecialchars($_SESSION['error']) ?>
                    <button type="button" class="close" data-dismiss="alert">&times;</button>
                </div>
                <?php unset($_SESSION['error']); ?>
            <?php endif; ?>

            <!-- Filter Card -->
            <div class="card border-0 shadow-sm mb-4" style="border-radius:10px;">
                <div class="card-body py-3">
                    <form method="GET" action="index.php" class="row align-items-end">
                        <div class="col-md-4 col-sm-6 mb-2 mb-md-0">
                            <label class="small font-weight-bold text-muted mb-1">Akun Kas / Bank (COA)</label>
                            <select name="id_coa" class="form-control form-control-sm">
                                <option value="0">-- Semua Akun Kas / Bank --</option>
                                <?php foreach ($coa_kas_list as $cb): ?>
                                    <option value="<?= (int)$cb['id_coa'] ?>" <?= ($filter_coa == (int)$cb['id_coa']) ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($cb['kode_akun'] . ' - ' . $cb['nama_akun']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-3 col-sm-6 mb-2 mb-md-0">
                            <label class="small font-weight-bold text-muted mb-1">Rentang Dari</label>
                            <input type="date" name="start_date" class="form-control form-control-sm" value="<?= htmlspecialchars($filter_start) ?>">
                        </div>
                        <div class="col-md-3 col-sm-6 mb-2 mb-md-0">
                            <label class="small font-weight-bold text-muted mb-1">Sampai Dengan</label>
                            <input type="date" name="end_date" class="form-control form-control-sm" value="<?= htmlspecialchars($filter_end) ?>">
                        </div>
                        <div class="col-md-2 col-sm-6 text-right">
                            <button type="submit" class="btn btn-sm btn-primary font-weight-bold"><i class="fas fa-filter mr-1"></i> Filter</button>
                            <a href="index.php" class="btn btn-sm btn-light border" title="Reset"><i class="fas fa-undo"></i></a>
                        </div>
                    </form>
                </div>
            </div>

            <!-- Tabel Daftar Upload Mutasi Rekening -->
            <div class="card border-0 shadow-sm" style="border-radius:10px;">
                <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center border-bottom">
                    <h5 class="card-title font-weight-bold mb-0 text-dark">
                        Riwayat Upload Mutasi Rekening (<?= count($upload_rows) ?>)
                    </h5>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-hover mb-0 table-mutasi">
                            <thead>
                                <tr>
                                    <th width="4%">No</th>
                                    <th>Akun Kas / Bank (COA)</th>
                                    <th>Rentang Waktu</th>
                                    <th>Nomor Rekening</th>
                                    <th>Bank</th>
                                    <th>Cabang</th>
                                    <th>Atas Nama</th>
                                    <th>Peruntukan</th>
                                    <th class="text-right">Uang Masuk</th>
                                    <th class="text-right">Uang Keluar</th>
                                    <th class="text-right">Saldo Bank</th>
                                    <th class="text-center">Aksi</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($upload_rows)): ?>
                                    <tr>
                                        <td colspan="12" class="text-center py-5 text-muted">
                                            <i class="fas fa-file-excel fa-3x mb-3 text-secondary d-block"></i>
                                            Belum ada file mutasi rekening yang diunggah. Klik tombol <strong>Upload Mutasi Rekening</strong> untuk memulai.
                                        </td>
                                    </tr>
                                <?php else: $no = 1; foreach ($upload_rows as $up):
                                    $akun_disp = !empty($up['coa_nama'])
                                        ? ($up['coa_kode'] . ' - ' . $up['coa_nama'])
                                        : $up['nama_kas_cabang'];
                                ?>
                                    <tr>
                                        <td><?= $no++ ?></td>
                                        <td>
                                            <strong><?= htmlspecialchars($akun_disp) ?></strong>
                                            <div class="small text-muted font-monospace"><?= htmlspecialchars($up['no_upload']) ?></div>
                                            <?php if (!empty($up['budget_name'])): ?>
                                                <div class="small text-primary font-weight-bold"><i class="fas fa-wallet mr-1"></i><?= htmlspecialchars($up['budget_name']) ?> (Rp <?= number_format((float)$up['budget_total_allocation'], 0, ',', '.') ?>)</div>
                                            <?php endif; ?>
                                        </td>
                                        <td style="white-space:nowrap;">
                                            <span class="font-weight-bold text-dark">
                                                <?= date('d/m/Y', strtotime($up['periode_awal'])) ?> &ndash; <?= date('d/m/Y', strtotime($up['periode_akhir'])) ?>
                                            </span>
                                            <div class="small text-muted"><?= (int)$up['total_rows'] ?> baris</div>
                                        </td>
                                        <td class="font-monospace text-primary font-weight-bold"><?= htmlspecialchars($up['nomor_rekening'] ?: '—') ?></td>
                                        <td class="font-weight-bold"><?= htmlspecialchars($up['nama_bank'] ?: '—') ?></td>
                                        <td><?= htmlspecialchars($up['cabang_bank'] ?: '—') ?></td>
                                        <td><?= htmlspecialchars($up['atas_nama'] ?: '—') ?></td>
                                        <td><?= htmlspecialchars($up['peruntukan'] ?: '—') ?></td>
                                        <td class="text-right font-weight-bold text-success" style="white-space:nowrap;">
                                            Rp <?= mutasi_fmt_money($up['total_masuk']) ?>
                                        </td>
                                        <td class="text-right font-weight-bold text-danger" style="white-space:nowrap;">
                                            Rp <?= mutasi_fmt_money($up['total_keluar']) ?>
                                        </td>
                                        <td class="text-right font-weight-bold text-dark" style="white-space:nowrap;">
                                            Rp <?= mutasi_fmt_money($up['saldo_akhir']) ?>
                                        </td>
                                        <td class="text-center" style="white-space:nowrap;">
                                            <a href="detail.php?id=<?= (int)$up['id_upload'] ?>" class="btn btn-sm btn-info text-white font-weight-bold" title="Buka Detail Penuh">
                                                <i class="fas fa-eye"></i> Detail
                                            </a>
                                            <a href="../uploads/mutasi_bank/<?= urlencode($up['file_name']) ?>" target="_blank" class="btn btn-sm btn-light border text-secondary" title="Unduh File Asli">
                                                <i class="fas fa-download"></i>
                                            </a>
                                            <?php if ($is_admin || $auth->hasPermission('acc_mutasi_bank', 'delete')): ?>
                                                <a href="action.php?action=delete_upload&id=<?= (int)$up['id_upload'] ?>"
                                                   class="btn btn-sm btn-light border text-danger"
                                                   title="Hapus"
                                                   data-confirm="Hapus data upload mutasi <?= htmlspecialchars($up['no_upload']) ?> beserta seluruh detailnya?"
                                                   data-confirm-type="delete">
                                                    <i class="fas fa-trash-alt"></i>
                                                </a>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

        </div>
    </div>
</div>

<!-- Modal Upload Mutasi Rekening -->
<div class="modal fade" id="modalUploadMutasi" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <form action="action.php" method="POST" enctype="multipart/form-data" id="formUploadMutasi" class="modal-content" style="border-radius:10px; overflow:hidden;">
            <input type="hidden" name="action" value="upload_mutasi">
            <div class="modal-header bg-primary text-white" style="background: linear-gradient(135deg, #18aefa 0%, #0d8abc 100%) !important; color: #fff !important;">
                <h5 class="modal-title font-weight-bold">
                    <i class="fas fa-upload mr-1"></i> Upload Mutasi Rekening
                </h5>
                <button type="button" class="close text-white" data-dismiss="modal">&times;</button>
            </div>
            <div class="modal-body p-4">
                <div class="form-group">
                    <label class="small font-weight-bold text-dark">Pilihan Kas / Bank (COA) <span class="text-danger">*</span></label>
                    <select name="id_coa" class="form-control font-weight-bold" required>
                        <option value="">-- Pilih Akun Kas / Bank (COA) --</option>
                        <?php foreach ($coa_kas_list as $cb): ?>
                            <option value="<?= (int)$cb['id_coa'] ?>">
                                <?= htmlspecialchars($cb['kode_akun'] . ' - ' . $cb['nama_akun']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="form-group">
                    <label class="small font-weight-bold text-dark">Sumber Anggaran Bulanan <small class="text-muted font-weight-normal">(Opsional — otomatis cocokkan cabang &amp; periode)</small></label>
                    <select name="id_budget" class="form-control form-control-sm">
                        <option value="0">-- Otomatis Cocokkan Cabang &amp; Periode --</option>
                        <?php foreach ($budget_options as $bo): ?>
                            <option value="<?= (int)$bo['id_budget'] ?>">
                                [<?= htmlspecialchars($bo['nama_cabang'] ?: '-') ?>] <?= htmlspecialchars($bo['budget_name']) ?> — Rp <?= number_format((float)$bo['total_allocation'], 0, ',', '.') ?> (<?= htmlspecialchars($bo['status']) ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="form-row">
                    <div class="col-md-6 form-group">
                        <label class="small font-weight-bold text-dark">Rentang Waktu (Dari) <span class="text-danger">*</span></label>
                        <input type="date" name="periode_awal" id="mutPeriodeAwal" class="form-control" value="<?= date('Y-m-01') ?>" required>
                    </div>
                    <div class="col-md-6 form-group">
                        <label class="small font-weight-bold text-dark">Rentang Waktu (Sampai) <span class="text-danger">*</span></label>
                        <input type="date" name="periode_akhir" id="mutPeriodeAkhir" class="form-control" value="<?= date('Y-m-t') ?>" required>
                    </div>
                </div>

                <div class="form-group mb-0">
                    <label class="small font-weight-bold text-dark">Upload File Mutasi (.xls / .xlsx / .csv / .pdf) <span class="text-danger">*</span></label>
                    <div class="drop-zone-mut" onclick="document.getElementById('mutasiFileInput').click()">
                        <i class="fas fa-file-excel text-success fa-2x mb-2 d-block"></i>
                        <div class="small text-muted mb-1" id="mutFileLabel">Klik untuk memilih file Excel asli dari bank (.xls / .xlsx), CSV, atau PDF mutasi rekening</div>
                        <input type="file" id="mutasiFileInput" name="mutasi_file" accept=".xlsx,.xls,.csv,.pdf" required style="display:none;" onchange="onMutFilePicked(this)">
                    </div>
                </div>
            </div>
            <div class="modal-footer bg-light">
                <button type="button" class="btn btn-light border px-3" data-dismiss="modal">Batal</button>
                <button type="submit" class="btn btn-primary px-4 font-weight-bold" id="btnSubmitUpload">
                    <i class="fas fa-upload mr-1"></i> Upload &amp; Proses
                </button>
            </div>
        </form>
    </div>
</div>

<?php
if ($layout_dir && file_exists($layout_dir . '/footer.php')) include $layout_dir . '/footer.php';
?>
<script>
function onMutFilePicked(input) {
    var lbl = document.getElementById('mutFileLabel');
    if (input.files && input.files.length > 0) {
        var f = input.files[0];
        lbl.innerHTML = '<strong class="text-dark"><i class="fas fa-check-circle text-success mr-1"></i> ' + f.name + '</strong> (' + (f.size / 1024).toFixed(1) + ' KB)';
    } else {
        lbl.textContent = 'Klik untuk memilih file Excel (.xlsx) atau CSV (.csv) mutasi rekening';
    }
}

$('#formUploadMutasi').on('submit', function(e) {
    var p1 = $('#mutPeriodeAwal').val();
    var p2 = $('#mutPeriodeAkhir').val();
    if (p1 && p2 && p1 > p2) {
        e.preventDefault();
        showAlert('Tanggal mulai tidak boleh melebihi tanggal akhir!', 'warning');
        return false;
    }
    var fileInp = document.getElementById('mutasiFileInput');
    if (!fileInp || !fileInp.files || fileInp.files.length === 0) {
        e.preventDefault();
        showAlert('Silakan pilih file mutasi rekening (.xlsx atau .csv) terlebih dahulu!', 'warning');
        return false;
    }
    $('#btnSubmitUpload').prop('disabled', true).html('<i class="fas fa-spinner fa-spin mr-1"></i> Memproses...');
    return true;
});
</script>
</body>
</html>
