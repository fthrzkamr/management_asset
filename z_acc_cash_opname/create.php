<?php
require_once __DIR__ . '/../dist/config/config.php';
require_once __DIR__ . '/../dist/config/auth_helper.php';
require_once __DIR__ . '/../dist/config/acc_helper.php';
require_once __DIR__ . '/../dist/config/ppx_helper.php';
require_once __DIR__ . '/scope_helper.php';

$auth = new AuthHelper($conn);
if (!$auth->isLoggedIn()) {
    header("Location: ../login.php");
    exit();
}
$auth->requirePermission('acc_cash_opname', 'create');

init_acc_fase3_db($conn);
init_ppx_fase2_db($conn);

$user_id   = (int)$_SESSION['id_user'];
$user_name = $_SESSION['nama_user'] ?? 'Petugas';
$has_global = cash_opname_has_global_access($auth);
$user_cab   = cash_opname_get_user_cabang_ppx($conn, $user_id);

// Ambil semua cabang PPX aktif (untuk mapping nama cabang -> id_cabang_ppx)
$all_cabang_ref = [];
$cab_ref_q = mysqli_query($conn, "SELECT id_cabang_ppx, kode_cabang, nama_cabang FROM ppx_master_cabang WHERE status = 'Aktif' ORDER BY nama_cabang ASC");
if ($cab_ref_q) {
    while ($cr = mysqli_fetch_assoc($cab_ref_q)) $all_cabang_ref[] = $cr;
}

// Ambil cabang PPX (dibatasi ke cabang user bila tidak punya akses global)
$cab_where = "status = 'Aktif'";
if (!$has_global && $user_cab !== null) {
    $cab_where .= " AND id_cabang_ppx = " . (int)$user_cab['id_cabang_ppx'];
}
$cab_q = mysqli_query($conn, "SELECT id_cabang_ppx, kode_cabang, nama_cabang FROM ppx_master_cabang WHERE $cab_where ORDER BY nama_cabang ASC");
$all_cabang = [];
if ($cab_q) {
    while ($c = mysqli_fetch_assoc($cab_q)) $all_cabang[] = $c;
}

// Akun Kas & Bank COA (1101* = Kas Fisik/Operasional, 1102* = Rekening Bank)
$coa_where = "status = 'Aktif' AND is_header = 0 AND (kode_akun LIKE '1101%' OR kode_akun LIKE '1102%' OR parent_kode IN ('1101', '1102'))";
if (!$has_global && $user_cab !== null) {
    $cid = (int)$user_cab['id_cabang_ppx'];
    $cname = mysqli_real_escape_string($conn, $user_cab['nama_cabang']);
    $coa_where .= " AND (id_cabang_ppx = $cid OR nama_akun LIKE '%$cname%')";
}
$kas_coa_q = mysqli_query($conn, "SELECT id_coa, kode_akun, nama_akun, id_cabang_ppx FROM acc_coa WHERE $coa_where ORDER BY kode_akun ASC");
$all_kas_coa = [];
if ($kas_coa_q) {
    while ($kc = mysqli_fetch_assoc($kas_coa_q)) {
        $kc['eff_cab'] = cash_opname_resolve_cabang_id($all_cabang_ref, (int)($kc['id_cabang_ppx'] ?? 0), (string)($kc['nama_akun'] ?? ''));
        $kc['is_bank'] = (strpos((string)$kc['kode_akun'], '1102') === 0) ? 1 : 0;
        $all_kas_coa[] = $kc;
    }
}

// Daftar upload mutasi rekening dari acc_mutasi_upload (diunggah oleh user yang berhak di menu Mutasi Bank)
if ($has_global) {
    $mutasi_uploads_raw = cash_opname_get_mutasi_uploads($conn, null);
} elseif ($user_cab !== null) {
    $mutasi_uploads_raw = cash_opname_get_mutasi_uploads($conn, $user_cab);
} else {
    $mutasi_uploads_raw = [];
}
$mutasi_uploads = [];
foreach ($mutasi_uploads_raw as $mu) {
    $haystack = trim(($mu['nama_akun'] ?? '') . ' ' . ($mu['nama_kas_cabang'] ?? '') . ' ' . ($mu['peruntukan'] ?? ''));
    $mu['eff_cab'] = cash_opname_resolve_cabang_id(
        $all_cabang_ref,
        (int)($mu['id_cabang_ppx'] ?: ($mu['coa_id_cabang_ppx'] ?? 0)),
        $haystack
    );
    $mu['akun_lbl'] = $mu['kode_akun'] ? ($mu['kode_akun'] . ' - ' . $mu['nama_akun']) : $mu['nama_kas_cabang'];
    $mu['per_lbl']  = date('d/m/Y', strtotime($mu['periode_awal'])) . ' s/d ' . date('d/m/Y', strtotime($mu['periode_akhir']));
    $mu['is_bank']  = ($mu['kode_akun'] && strpos((string)$mu['kode_akun'], '1102') === 0) ? 1 : 0;
    $mu['is_opnamed'] = !empty($mu['linked_id_opname']) ? 1 : 0;
    $mutasi_uploads[] = $mu;
}

$branch_budgets_raw = cash_opname_get_branch_budgets($conn, $has_global ? null : $user_cab);

$preselect_upload_id = isset($_GET['id_mutasi_upload']) ? (int)$_GET['id_mutasi_upload'] : 0;
$preselect_cab_id = 0;
if ($preselect_upload_id > 0) {
    foreach ($mutasi_uploads as $mu) {
        if ((int)$mu['id_upload'] === $preselect_upload_id) {
            if (!empty($mu['linked_id_opname'])) {
                $_SESSION['error'] = 'Mutasi ' . htmlspecialchars($mu['no_upload']) . ' sudah pernah di-Cash Opname (' . htmlspecialchars($mu['linked_no_opname']) . ').';
                header("Location: index.php");
                exit();
            }
            $preselect_cab_id = (int)$mu['eff_cab'];
            break;
        }
    }
}

// Default periode minggu
$day = (int)date('d');
$week_num = ceil($day / 7);
$month_name = date('F Y');
$default_week = "Minggu ke-{$week_num} ({$month_name})";
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Form Cash Opname Mingguan – Accounting PT DFM</title>
    <link rel="icon" href="../assets/img/dua.png" type="image/png">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <style>
        .denom-card { background: #fff; border-radius: 10px; border: 1px solid #e2e8f0; padding: 16px; margin-bottom: 20px; }
        .denom-header { font-weight: 700; font-size: 14px; color: #1e293b; margin-bottom: 12px; border-bottom: 1px solid #e2e8f0; padding-bottom: 8px; }
        .denom-row { display: flex; align-items: center; justify-content: space-between; margin-bottom: 8px; }
        .denom-label { font-weight: 600; font-size: 13.5px; width: 140px; color: #334155; }
        .denom-input { width: 100px; text-align: right; font-weight: 700; }
        .denom-subtotal { font-weight: 700; font-size: 13.5px; width: 160px; text-align: right; color: #0f172a; }
        .summary-box { background: #f8fafc; border-radius: 12px; border: 2px dashed #cbd5e1; padding: 20px; text-align: center; }
        .status-banner { border-radius: 8px; padding: 12px 16px; font-weight: 700; font-size: 14px; margin-top: 14px; display: none; }
    </style>
</head>
<body>
<div class="main-wrapper">
    <?php
    $layout_dir = realpath(__DIR__ . '/../layouts');
    if ($layout_dir && file_exists($layout_dir . '/navbar.php')) include $layout_dir . '/navbar.php';
    ?>

    <div class="page-wrapper">
        <div class="content container-fluid">
            <!-- Breadcrumb -->
            <div class="page-header mb-4">
                <div class="row align-items-center">
                    <div class="col-sm-8">
                        <h3 class="page-title text-dark font-weight-bold">
                            <i class="fas fa-coins text-warning mr-2"></i> Form Pemeriksaan Fisik Kas (Cash Opname)
                        </h3>
                        <ul class="breadcrumb bg-transparent p-0 mb-0">
                            <li class="breadcrumb-item"><a href="../index.php">Dashboard</a></li>
                            <li class="breadcrumb-item"><a href="index.php">Cash Opname</a></li>
                            <li class="breadcrumb-item active">Buat Laporan Baru</li>
                        </ul>
                    </div>
                    <div class="col-sm-4 text-right">
                        <a href="index.php" class="btn btn-light border font-weight-bold">
                            <i class="fas fa-arrow-left mr-1"></i> Kembali ke Daftar
                        </a>
                    </div>
                </div>
            </div>

            <form action="action.php" method="POST" enctype="multipart/form-data">
                <input type="hidden" name="action" value="save_opname">
                <input type="hidden" name="id_opname" value="0">

                <div class="row">
                    <!-- Kolom Kiri: Informasi Pemeriksaan & Denominasi Fisik -->
                    <div class="col-lg-8">
                        <div class="card border-0 shadow-sm mb-4" style="border-radius:10px;">
                            <div class="card-header bg-white py-3 border-bottom">
                                <h5 class="card-title font-weight-bold mb-0 text-dark">
                                    <i class="fas fa-info-circle text-primary mr-1"></i> Data Pemeriksaan Kas &amp; Referensi Mutasi
                                </h5>
                            </div>
                            <div class="card-body">
                                <div class="row">
                                    <div class="col-md-6 form-group">
                                        <label class="small font-weight-bold">Cabang yang Diperiksa <span class="text-danger">*</span></label>
                                        <select name="id_cabang_ppx" id="selectCabangOpname" class="form-control font-weight-bold" required onchange="onCabangChange(true)">
                                            <?php if (count($all_cabang) > 1): ?>
                                                <option value="">-- Pilih Cabang --</option>
                                            <?php endif; ?>
                                            <?php foreach ($all_cabang as $cb):
                                                $is_cb_sel = ($preselect_cab_id > 0)
                                                    ? ($preselect_cab_id === (int)$cb['id_cabang_ppx'])
                                                    : (count($all_cabang) === 1 || ($user_cab && (int)$user_cab['id_cabang_ppx'] === (int)$cb['id_cabang_ppx']));
                                            ?>
                                                <option value="<?= (int)$cb['id_cabang_ppx'] ?>"
                                                    data-nama="<?= htmlspecialchars($cb['nama_cabang']) ?>"
                                                    <?= $is_cb_sel ? 'selected' : '' ?>>
                                                    [<?= htmlspecialchars($cb['kode_cabang']) ?>] <?= htmlspecialchars($cb['nama_cabang']) ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="col-md-6 form-group">
                                        <label class="small font-weight-bold">Akun Kas / Bank (COA)</label>
                                        <div id="wrapAkunKasAuto" style="display:none;">
                                            <div class="form-control bg-light font-weight-bold text-dark d-flex align-items-center justify-content-between" style="height:auto; min-height:38px;">
                                                <span id="autoAkunKasLabel" class="text-truncate">-</span>
                                                <span class="badge badge-success ml-2 flex-shrink-0" id="autoAkunKasBadge">Otomatis</span>
                                            </div>
                                        </div>
                                        <div id="wrapAkunKasManual">
                                            <select name="id_coa_kas" id="selectAkunKas" class="form-control" onchange="handleAkunKasChange()">
                                                <option value="">-- Pilih Akun Kas / Bank COA --</option>
                                                <?php foreach ($all_kas_coa as $kc): ?>
                                                    <option value="<?= (int)$kc['id_coa'] ?>"
                                                            data-is-bank="<?= (int)$kc['is_bank'] ?>"
                                                            data-id-cabang="<?= (int)$kc['eff_cab'] ?>"
                                                            data-kode="<?= htmlspecialchars($kc['kode_akun']) ?>"
                                                            data-nama="<?= htmlspecialchars($kc['nama_akun']) ?>">
                                                        [<?= htmlspecialchars($kc['kode_akun']) ?>] <?= htmlspecialchars($kc['nama_akun']) ?><?= $kc['is_bank'] ? ' (Rekening Bank)' : '' ?>
                                                    </option>
                                                <?php endforeach; ?>
                                            </select>
                                        </div>
                                    </div>
                                </div>

                                <!-- Referensi Mutasi Rekening (Otomatis terhubung saat mutasi cabang sudah diupload) -->
                                <div class="form-group p-3 rounded border" id="boxMutasiSection" style="background:#f8fafc;">
                                    <div class="d-flex justify-content-between align-items-center mb-1">
                                        <label class="small font-weight-bold text-primary mb-0">
                                            <i class="fas fa-file-invoice-dollar mr-1"></i> Referensi Mutasi Rekening
                                        </label>
                                        <?php if ($has_global): ?>
                                        <button type="button" class="btn btn-link btn-sm p-0 small font-weight-bold" id="btnToggleManualMutasi" style="display:none;" onclick="toggleManualMutasiMode()">
                                            Input Manual
                                        </button>
                                        <?php endif; ?>
                                    </div>

                                    <div id="autoMutasiInfoBox" class="small text-dark mb-1" style="display:none;"></div>

                                    <div id="wrapMutasiSelect" style="display:none;">
                                        <select name="id_mutasi_upload" id="selectMutasiUpload" class="form-control form-control-sm font-weight-bold" onchange="onMutasiUploadChange()">
                                            <option value="0">-- Pilih Data Mutasi Upload (atau kosongkan untuk input manual) --</option>
                                            <?php foreach ($mutasi_uploads as $mu):
                                                $is_opd = !empty($mu['linked_id_opname']);
                                            ?>
                                                <option value="<?= (int)$mu['id_upload'] ?>"
                                                        data-id-coa="<?= (int)($mu['id_coa'] ?? 0) ?>"
                                                        data-id-cabang="<?= (int)$mu['eff_cab'] ?>"
                                                        data-nama-akun="<?= htmlspecialchars($mu['akun_lbl']) ?>"
                                                        <?= $is_opd ? 'disabled' : '' ?>>
                                                    <?= $is_opd ? '[Sudah Opname: ' . htmlspecialchars($mu['linked_no_opname']) . '] ' : '[Belum Opname] ' ?><?= htmlspecialchars($mu['akun_lbl']) ?> | <?= $mu['per_lbl'] ?> | Saldo Akhir: Rp <?= number_format((float)$mu['saldo_akhir'], 0, ',', '.') ?> (<?= htmlspecialchars($mu['no_upload']) ?>)
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>

                                    <small class="text-muted d-block mt-1" id="mutasiSaldoHint">
                                        <i class="fas fa-info-circle mr-1"></i> Memeriksa data mutasi cabang...
                                    </small>
                                </div>

                                <div class="form-group">
                                    <div class="d-flex justify-content-between align-items-center mb-1">
                                        <label class="small font-weight-bold mb-0">
                                            <i class="fas fa-wallet text-primary mr-1"></i> Sumber Anggaran Bulanan
                                        </label>
                                        <span class="badge badge-light border text-muted" id="budgetAutoBadge" style="display:none;">Otomatis</span>
                                    </div>
                                    <select name="id_budget" id="selectBudgetOpname" class="form-control form-control-sm font-weight-bold">
                                        <option value="0">-- Tidak tertaut ke Anggaran Bulanan --</option>
                                    </select>
                                </div>

                                <div class="row">
                                    <div class="col-md-4 form-group mb-0">
                                        <label class="small font-weight-bold">Tanggal Opname <span class="text-danger">*</span></label>
                                        <input type="date" name="tanggal_opname" id="inputTanggalOpname" class="form-control" value="<?= date('Y-m-d') ?>" required onchange="onTanggalOpnameChange()">
                                    </div>
                                    <div class="col-md-4 form-group mb-0">
                                        <label class="small font-weight-bold">Periode Minggu <span class="text-danger">*</span></label>
                                        <input type="text" name="periode_minggu" id="inputPeriodeMinggu" class="form-control" value="<?= htmlspecialchars($default_week) ?>" oninput="periodeMingguEdited = true;" required>
                                    </div>
                                    <div class="col-md-4 form-group mb-0">
                                        <label class="small font-weight-bold">Saldo Buku Kas (Sistem) <span class="text-danger">*</span></label>
                                        <div class="input-group">
                                            <div class="input-group-prepend"><span class="input-group-text font-weight-bold">Rp</span></div>
                                            <input type="text" name="saldo_buku" id="saldoBuku" class="form-control font-weight-bold text-right" placeholder="0" value="0" oninput="formatRupiahInput(this); calculateDenominations();" required>
                                        </div>
                                        <small class="text-muted" id="bankSaldoHint" style="display:none;"></small>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Kalkulator Rincian Pecahan Uang Fisik (Kas 1101*) -->
                        <div class="card border-0 shadow-sm mb-4" id="cardDenomKas" style="border-radius:10px;">
                            <div class="card-header bg-white py-3 border-bottom d-flex justify-content-between align-items-center">
                                <h5 class="card-title font-weight-bold mb-0 text-dark">
                                    <i class="fas fa-calculator text-success mr-1"></i> Penghitungan Fisik Uang di Brankas (Denominasi)
                                </h5>
                                <button type="button" class="btn btn-sm btn-outline-secondary" onclick="resetDenominations()">
                                    <i class="fas fa-undo mr-1"></i> Reset Nol
                                </button>
                            </div>
                            <div class="card-body">
                                <div class="row">
                                    <div class="col-md-6">
                                        <div class="denom-card">
                                            <div class="denom-header text-primary">
                                                <i class="fas fa-money-bill-wave mr-1"></i> Uang Kertas
                                            </div>
                                            <?php
                                            $kertas = [
                                                ['key' => 'k_100k', 'val' => 100000, 'label' => 'Rp 100.000'],
                                                ['key' => 'k_50k',  'val' => 50000,  'label' => 'Rp 50.000'],
                                                ['key' => 'k_20k',  'val' => 20000,  'label' => 'Rp 20.000'],
                                                ['key' => 'k_10k',  'val' => 10000,  'label' => 'Rp 10.000'],
                                                ['key' => 'k_5k',   'val' => 5000,   'label' => 'Rp 5.000'],
                                                ['key' => 'k_2k',   'val' => 2000,   'label' => 'Rp 2.000'],
                                                ['key' => 'k_1k',   'val' => 1000,   'label' => 'Rp 1.000'],
                                            ];
                                            foreach ($kertas as $item): ?>
                                                <div class="denom-row">
                                                    <span class="denom-label"><?= $item['label'] ?></span>
                                                    <span class="text-muted small mr-1">&times;</span>
                                                    <input type="number" min="0" name="<?= $item['key'] ?>" id="<?= $item['key'] ?>" class="form-control form-control-sm denom-input" value="0" data-value="<?= $item['val'] ?>" oninput="calculateDenominations()">
                                                    <span class="denom-subtotal" id="sub_<?= $item['key'] ?>">Rp 0</span>
                                                </div>
                                            <?php endforeach; ?>
                                        </div>
                                    </div>
                                    <div class="col-md-6">
                                        <div class="denom-card">
                                            <div class="denom-header text-warning">
                                                <i class="fas fa-coins mr-1"></i> Uang Logam (Koin)
                                            </div>
                                            <?php
                                            $koin = [
                                                ['key' => 'c_1000', 'val' => 1000, 'label' => 'Rp 1.000 (Koin)'],
                                                ['key' => 'c_500',  'val' => 500,  'label' => 'Rp 500 (Koin)'],
                                                ['key' => 'c_200',  'val' => 200,  'label' => 'Rp 200 (Koin)'],
                                                ['key' => 'c_100',  'val' => 100,  'label' => 'Rp 100 (Koin)'],
                                            ];
                                            foreach ($koin as $item): ?>
                                                <div class="denom-row">
                                                    <span class="denom-label"><?= $item['label'] ?></span>
                                                    <span class="text-muted small mr-1">&times;</span>
                                                    <input type="number" min="0" name="<?= $item['key'] ?>" id="<?= $item['key'] ?>" class="form-control form-control-sm denom-input" value="0" data-value="<?= $item['val'] ?>" oninput="calculateDenominations()">
                                                    <span class="denom-subtotal" id="sub_<?= $item['key'] ?>">Rp 0</span>
                                                </div>
                                            <?php endforeach; ?>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Input Saldo Fisik manual (khusus akun Rekening Bank 1102*) -->
                        <div class="card border-0 shadow-sm mb-4" id="cardFisikBank" style="border-radius:10px; display:none;">
                            <div class="card-header bg-white py-3 border-bottom">
                                <h5 class="card-title font-weight-bold mb-0 text-dark">
                                    <i class="fas fa-university text-primary mr-1"></i> Saldo Riil Rekening (sesuai Rekening Koran / e-Banking)
                                </h5>
                            </div>
                            <div class="card-body">
                                <small class="text-muted d-block mb-2">Akun ini rekening bank (1102) — masukkan saldo riil rekening sesuai pengecekan rekening koran/e-banking untuk dibandingkan dengan saldo mutasi sistem.</small>
                                <div class="input-group">
                                    <div class="input-group-prepend"><span class="input-group-text font-weight-bold">Rp</span></div>
                                    <input type="text" name="saldo_fisik_bank" id="saldoFisikBank" class="form-control font-weight-bold text-right" placeholder="0" value="0" oninput="formatRupiahInput(this); calculateDenominations();">
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Kolom Kanan: Pemeriksa, Keterangan & Bukti Fisik -->
                    <div class="col-lg-4">
                        <div class="card border-0 shadow-sm mb-4" style="border-radius:10px;">
                            <div class="card-header bg-white py-3 border-bottom">
                                <h5 class="card-title font-weight-bold mb-0 text-dark">
                                    <i class="fas fa-user-check text-secondary mr-1"></i> Pemeriksa &amp; Bukti Fisik
                                </h5>
                            </div>
                            <div class="card-body">
                                <div class="form-group">
                                    <label class="small font-weight-bold">Nama Petugas Pemeriksa <span class="text-danger">*</span></label>
                                    <input type="text" name="petugas_opname" class="form-control font-weight-bold" value="<?= htmlspecialchars($user_name) ?>" required>
                                </div>
                                <div class="form-group">
                                    <label class="small font-weight-bold">Nama Saksi Pemeriksa</label>
                                    <input type="text" name="saksi_opname" class="form-control" placeholder="Nama saksi / staff lain">
                                </div>
                                <div class="form-group">
                                    <label class="small font-weight-bold">Penjelasan Selisih / Catatan (Jika Ada)</label>
                                    <textarea name="keterangan_selisih" class="form-control" rows="2" placeholder="Jelaskan alasan jika terdapat selisih atau catatan tambahan..."></textarea>
                                </div>
                                <div class="form-group mb-0">
                                    <label class="small font-weight-bold">Foto Fisik Uang / Berita Acara</label>
                                    <input type="file" name="bukti_foto" class="form-control-file border p-2 rounded" accept=".jpg,.jpeg,.png,.pdf">
                                    <small class="text-muted">Foto fisik uang di brankas atau scan berita acara bertanda tangan.</small>
                                </div>
                            </div>
                            <div class="card-footer bg-light p-3">
                                <button type="submit" name="submit_action" value="draft" class="btn btn-outline-primary btn-block font-weight-bold mb-2">
                                    <i class="fas fa-save mr-1"></i> Simpan Sebagai Draft
                                </button>
                                <?php if ($auth->hasPermission('acc_cash_opname', 'approve')): ?>
                                <button type="submit" name="submit_action" value="submit" class="btn btn-primary btn-block font-weight-bold shadow-sm" style="background:#1e3a8a; border-color:#1e3a8a;">
                                    <i class="fas fa-check-circle mr-1"></i> Simpan &amp; Sahkan Hasil Opname
                                </button>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </div>
            </form>

        </div>
    </div>
</div>

<?php
include __DIR__ . '/mutasi_detail_modal_partial.php';
if ($layout_dir && file_exists($layout_dir . '/footer.php')) include $layout_dir . '/footer.php';
?>
<script>
const ALL_COAS = <?= json_encode(array_map(function($kc) {
    return [
        'id_coa'    => (int)$kc['id_coa'],
        'kode_akun' => (string)$kc['kode_akun'],
        'nama_akun' => (string)$kc['nama_akun'],
        'eff_cab'   => (int)$kc['eff_cab'],
        'is_bank'   => (int)$kc['is_bank'],
    ];
}, $all_kas_coa), JSON_UNESCAPED_UNICODE) ?>;

const ALL_MUTASI_UPLOADS = <?= json_encode(array_map(function($mu) {
    return [
        'id_upload'      => (int)$mu['id_upload'],
        'no_upload'      => (string)$mu['no_upload'],
        'id_coa'         => (int)($mu['id_coa'] ?? 0),
        'eff_cab'        => (int)$mu['eff_cab'],
        'akun_lbl'       => (string)$mu['akun_lbl'],
        'periode_awal'   => (string)$mu['periode_awal'],
        'periode_akhir'  => (string)$mu['periode_akhir'],
        'per_lbl'        => (string)$mu['per_lbl'],
        'nama_bank'      => (string)($mu['nama_bank'] ?: '-'),
        'nomor_rekening' => (string)($mu['nomor_rekening'] ?: ''),
        'saldo_akhir'       => (float)$mu['saldo_akhir'],
        'is_bank'           => (int)$mu['is_bank'],
        'is_opnamed'        => !empty($mu['linked_id_opname']) ? 1 : 0,
        'linked_no_opname'  => (string)($mu['linked_no_opname'] ?? ''),
        'id_budget'         => !empty($mu['id_budget']) ? (int)$mu['id_budget'] : 0,
        'budget_name'       => (string)($mu['budget_name'] ?? ''),
        'budget_alloc'      => (float)($mu['budget_total_allocation'] ?? 0),
    ];
}, $mutasi_uploads), JSON_UNESCAPED_UNICODE) ?>;

const ALL_BRANCH_BUDGETS = <?= json_encode(array_map(function($bb) {
    return [
        'id_budget'        => (int)$bb['id_budget'],
        'budget_name'      => (string)$bb['budget_name'],
        'period_month'     => (int)$bb['period_month'],
        'period_year'      => (int)$bb['period_year'],
        'tipe_anggaran'    => (string)($bb['tipe_anggaran'] ?? ''),
        'total_allocation' => (float)$bb['total_allocation'],
        'status'           => (string)$bb['status'],
        'eff_cab'          => (int)$bb['eff_cab'],
        'nama_cabang'      => (string)($bb['nama_cabang'] ?? ''),
    ];
}, $branch_budgets_raw), JSON_UNESCAPED_UNICODE) ?>;

const HAS_GLOBAL_ACCESS = <?= $has_global ? 'true' : 'false' ?>;
const DEFAULT_WEEK_LABEL = <?= json_encode($default_week) ?>;
let preselectUploadId = <?= (int)$preselect_upload_id ?>;
let periodeMingguEdited = false;
let forceManualMode = false;

function escapeHtml(str) {
    return String(str || '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;');
}

function setSaldoBukuLock(isLocked, hintHtml) {
    var saldoInput = document.getElementById('saldoBuku');
    var hint = document.getElementById('bankSaldoHint');
    if (isLocked) {
        saldoInput.readOnly = true;
        saldoInput.classList.add('bg-light');
    } else {
        saldoInput.readOnly = false;
        saldoInput.classList.remove('bg-light');
    }
    if (hintHtml) {
        hint.style.display = 'block';
        hint.innerHTML = hintHtml;
    } else {
        hint.style.display = 'none';
    }
}

function updatePhysicalCardMode() {
    var sel = document.getElementById('selectAkunKas');
    var opt = sel.selectedIndex >= 0 ? sel.options[sel.selectedIndex] : null;
    var isBank = opt && opt.getAttribute('data-is-bank') === '1';
    document.getElementById('cardDenomKas').style.display = isBank ? 'none' : 'block';
    document.getElementById('cardFisikBank').style.display = isBank ? 'block' : 'none';
}

function setAutoAkunKasDisplay(showAuto, labelText, badgeText) {
    document.getElementById('wrapAkunKasAuto').style.display = showAuto ? 'block' : 'none';
    document.getElementById('wrapAkunKasManual').style.display = showAuto ? 'none' : 'block';
    if (showAuto) {
        document.getElementById('autoAkunKasLabel').textContent = labelText || '-';
        document.getElementById('autoAkunKasBadge').textContent = badgeText || 'Otomatis';
    }
}

function rebuildCoaSelect(cabId, preferredCoaId) {
    var coaSel = document.getElementById('selectAkunKas');
    var branchCoas = cabId > 0 ? ALL_COAS.filter(c => c.eff_cab === cabId) : ALL_COAS.slice();
    var list = branchCoas.length > 0 ? branchCoas : ALL_COAS.slice();

    // Pastikan COA milik mutasi terpilih selalu ada di opsi
    if (preferredCoaId > 0 && !list.some(c => c.id_coa === preferredCoaId)) {
        var extra = ALL_COAS.find(c => c.id_coa === preferredCoaId);
        if (extra) list.unshift(extra);
    }

    coaSel.innerHTML = '';
    var defOpt = document.createElement('option');
    defOpt.value = '';
    defOpt.textContent = '-- Pilih Akun Kas / Bank COA --';
    coaSel.appendChild(defOpt);

    list.forEach(function(kc) {
        var o = document.createElement('option');
        o.value = kc.id_coa;
        o.setAttribute('data-is-bank', kc.is_bank ? '1' : '0');
        o.setAttribute('data-id-cabang', kc.eff_cab);
        o.setAttribute('data-kode', kc.kode_akun);
        o.setAttribute('data-nama', kc.nama_akun);
        o.textContent = '[' + kc.kode_akun + '] ' + kc.nama_akun + (kc.is_bank ? ' (Rekening Bank)' : '');
        coaSel.appendChild(o);
    });

    if (preferredCoaId > 0 && list.some(c => c.id_coa === preferredCoaId)) {
        coaSel.value = String(preferredCoaId);
    } else if (branchCoas.length >= 1) {
        coaSel.value = String(branchCoas[0].id_coa);
    } else {
        coaSel.value = '';
    }
    return branchCoas;
}

function rebuildMutasiSelect(cabId, selectedUploadId) {
    var mutSel = document.getElementById('selectMutasiUpload');
    var list = cabId > 0 ? ALL_MUTASI_UPLOADS.filter(u => u.eff_cab === cabId) : ALL_MUTASI_UPLOADS.slice();

    mutSel.innerHTML = '';
    var defOpt = document.createElement('option');
    defOpt.value = '0';
    defOpt.textContent = '-- Pilih Data Mutasi Upload (atau input manual) --';
    mutSel.appendChild(defOpt);

    list.forEach(function(mu) {
        var o = document.createElement('option');
        o.value = mu.id_upload;
        o.setAttribute('data-id-coa', mu.id_coa);
        o.setAttribute('data-id-cabang', mu.eff_cab);
        o.setAttribute('data-nama-akun', mu.akun_lbl);
        if (mu.is_opnamed) {
            o.disabled = true;
        }
        var saldoFmt = new Intl.NumberFormat('id-ID').format(Math.round(mu.saldo_akhir || 0));
        var prefix = mu.is_opnamed ? ('[Sudah Opname: ' + mu.linked_no_opname + '] ') : '[Belum Opname] ';
        o.textContent = prefix + mu.akun_lbl + ' | ' + mu.per_lbl + ' | Saldo Akhir: Rp ' + saldoFmt + ' (' + mu.no_upload + ')';
        mutSel.appendChild(o);
    });

    if (selectedUploadId > 0 && list.some(u => u.id_upload === selectedUploadId && !u.is_opnamed)) {
        mutSel.value = String(selectedUploadId);
    } else {
        mutSel.value = '0';
    }
    return list;
}

function rebuildBudgetSelect(cabId, preferredBudgetId, refDateStr, badgeLabel) {
    var bgtSel = document.getElementById('selectBudgetOpname');
    var bgtBadge = document.getElementById('budgetAutoBadge');
    var branchBudgets = cabId > 0 ? ALL_BRANCH_BUDGETS.filter(b => b.eff_cab === cabId) : ALL_BRANCH_BUDGETS.slice();
    var list = branchBudgets.slice();

    if (preferredBudgetId > 0 && !list.some(b => b.id_budget === preferredBudgetId)) {
        var extra = ALL_BRANCH_BUDGETS.find(b => b.id_budget === preferredBudgetId);
        if (extra) list.unshift(extra);
    }

    bgtSel.innerHTML = '';
    var defOpt = document.createElement('option');
    defOpt.value = '0';
    defOpt.textContent = '-- Tidak tertaut ke Anggaran Bulanan --';
    bgtSel.appendChild(defOpt);

    list.forEach(function(bb) {
        var o = document.createElement('option');
        o.value = bb.id_budget;
        var allocFmt = new Intl.NumberFormat('id-ID').format(Math.round(bb.total_allocation || 0));
        o.textContent = bb.budget_name + (bb.tipe_anggaran ? ' (' + bb.tipe_anggaran + ')' : '') + ' — Rp ' + allocFmt + ' [' + bb.status + ']';
        bgtSel.appendChild(o);
    });

    var chosenId = 0;
    var chosenBadge = '';
    if (preferredBudgetId > 0 && list.some(b => b.id_budget === preferredBudgetId)) {
        chosenId = preferredBudgetId;
        chosenBadge = badgeLabel || 'Otomatis dari Mutasi';
    } else if (branchBudgets.length > 0) {
        var refYr = 0, refMo = 0;
        if (refDateStr && refDateStr.length >= 7) {
            var parts = refDateStr.split('-');
            refYr = parseInt(parts[0], 10) || 0;
            refMo = parseInt(parts[1], 10) || 0;
        }
        var byPeriod = (refYr > 0 && refMo > 0)
            ? branchBudgets.find(b => b.period_year === refYr && b.period_month === refMo)
            : null;
        var chosen = byPeriod || branchBudgets.find(b => b.status === 'Active') || branchBudgets[0];
        if (chosen) {
            chosenId = chosen.id_budget;
            chosenBadge = byPeriod ? 'Otomatis Periode Cabang' : 'Otomatis Cabang';
        }
    }

    bgtSel.value = chosenId > 0 ? String(chosenId) : '0';
    if (chosenId > 0 && chosenBadge) {
        bgtBadge.style.display = 'inline-block';
        bgtBadge.className = 'badge badge-success';
        bgtBadge.textContent = chosenBadge;
    } else {
        bgtBadge.style.display = 'none';
    }
}

function findBestUploadForDate(uploads, tgl) {
    if (!uploads || uploads.length === 0) return null;
    var pending = uploads.filter(u => !u.is_opnamed);
    if (pending.length === 0) return null;

    if (preselectUploadId > 0) {
        var pre = pending.find(u => u.id_upload === preselectUploadId);
        if (pre) {
            preselectUploadId = 0;
            return pre;
        }
    }
    // Selalu dahulukan mutasi terlama yang belum di-Cash Opname agar tidak terlewati / ketiban mutasi baru
    return pending[0];
}

function renderMutasiSectionUI(matchedUploads, activeUpload) {
    var btnToggle = document.getElementById('btnToggleManualMutasi');
    var infoBox = document.getElementById('autoMutasiInfoBox');
    var wrapSelect = document.getElementById('wrapMutasiSelect');
    var pendingUploads = matchedUploads.filter(u => !u.is_opnamed);

    if (btnToggle) {
        btnToggle.style.display = (pendingUploads.length > 0) ? 'inline-block' : 'none';
        btnToggle.textContent = forceManualMode ? 'Gunakan Mutasi Otomatis' : 'Input Manual';
    }

    if (matchedUploads.length === 0) {
        infoBox.style.display = 'none';
        wrapSelect.style.display = 'none';
        document.getElementById('mutasiSaldoHint').innerHTML =
            '<i class="fas fa-info-circle mr-1"></i> Belum ada file mutasi yang diupload untuk cabang ini. Saldo buku dapat diisi manual.';
        return;
    }

    if (pendingUploads.length === 0 && !activeUpload) {
        infoBox.style.display = 'block';
        infoBox.innerHTML =
            '<div class="alert alert-success py-2 px-3 mb-2 small">' +
                '<i class="fas fa-check-circle mr-1"></i> Semua mutasi cabang (' + matchedUploads.length + ' file) sudah di-Cash Opname. Anda dapat mengisi saldo buku secara manual jika perlu opname tambahan.' +
            '</div>';
        wrapSelect.style.display = 'none';
        document.getElementById('mutasiSaldoHint').innerHTML =
            '<i class="fas fa-pen mr-1"></i> Tidak ada mutasi baru yang belum di-opname. Saldo buku dibuka untuk input manual.';
        return;
    }

    if (forceManualMode) {
        infoBox.style.display = 'none';
        wrapSelect.style.display = 'block';
        if (!activeUpload) {
            document.getElementById('mutasiSaldoHint').innerHTML =
                '<i class="fas fa-pen mr-1"></i> Mode input manual aktif. Pilih mutasi yang belum di-opname di atas jika ingin mengisi saldo buku otomatis.';
        }
        return;
    }

    if (activeUpload) {
        var warnPending = '';
        if (pendingUploads.length > 1) {
            warnPending =
                '<div class="alert alert-warning py-2 px-3 mb-2 small">' +
                    '<i class="fas fa-exclamation-circle mr-1"></i> Terdapat <strong>' + pendingUploads.length + ' mutasi cabang yang belum di-Cash Opname</strong>. Sistem otomatis memilih periode terlama (<strong>' + escapeHtml(activeUpload.per_lbl) + '</strong>) terlebih dahulu agar mutasi sebelumnya tidak tertinggal/ketiban.' +
                '</div>';
        }
        infoBox.style.display = 'block';
        infoBox.innerHTML = warnPending +
            '<div class="d-flex flex-wrap align-items-center justify-content-between bg-white border rounded px-2 py-2" style="gap:6px;">' +
                '<div>' +
                    '<span class="badge badge-primary mr-1">' + escapeHtml(activeUpload.no_upload) + '</span>' +
                    '<strong>' + escapeHtml(activeUpload.akun_lbl) + '</strong>' +
                    '<span class="text-muted ml-2">Periode: ' + escapeHtml(activeUpload.per_lbl) + '</span>' +
                '</div>' +
                '<div class="d-flex align-items-center" style="gap:6px;">' +
                    '<button type="button" class="btn btn-sm btn-outline-primary font-weight-bold py-0 px-2" style="font-size:12px;" onclick="openMutasiDetailModal(' + activeUpload.id_upload + ', document.getElementById(\'inputTanggalOpname\').value)">' +
                        '<i class="fas fa-list-alt mr-1"></i> Lihat Rincian' +
                    '</button>' +
                    '<span class="badge badge-light border text-success"><i class="fas fa-link mr-1"></i> Terhubung Otomatis</span>' +
                '</div>' +
            '</div>';
    } else {
        infoBox.style.display = 'none';
    }

    // Tampilkan dropdown jika terdapat > 1 mutasi yang belum di-opname sehingga pengaju bisa melihat antreannya
    wrapSelect.style.display = (pendingUploads.length > 1) ? 'block' : 'none';
}

function toggleManualMutasiMode() {
    forceManualMode = !forceManualMode;
    if (forceManualMode) {
        document.getElementById('selectMutasiUpload').value = '0';
        onMutasiUploadChange();
    } else {
        onCabangChange(true);
    }
}

function onCabangChange(resetToAuto) {
    if (resetToAuto) forceManualMode = false;
    var cabId = parseInt(document.getElementById('selectCabangOpname').value, 10) || 0;
    var tgl = document.getElementById('inputTanggalOpname').value || '';

    var matchedUploads = cabId > 0 ? ALL_MUTASI_UPLOADS.filter(u => u.eff_cab === cabId) : [];
    var bestUpload = (!forceManualMode) ? findBestUploadForDate(matchedUploads, tgl) : null;
    var selectedUploadId = bestUpload ? bestUpload.id_upload : 0;

    rebuildMutasiSelect(cabId, selectedUploadId);
    var branchCoas = rebuildCoaSelect(cabId, bestUpload ? bestUpload.id_coa : 0);
    rebuildBudgetSelect(
        cabId,
        bestUpload ? (bestUpload.id_budget || 0) : 0,
        bestUpload ? bestUpload.periode_awal : tgl,
        (bestUpload && bestUpload.id_budget) ? 'Otomatis dari Mutasi' : ''
    );

    if (bestUpload) {
        var coaSel = document.getElementById('selectAkunKas');
        var coaOpt = coaSel.selectedIndex >= 0 ? coaSel.options[coaSel.selectedIndex] : null;
        var coaLbl = (coaOpt && coaOpt.value) ? coaOpt.textContent : bestUpload.akun_lbl;
        if (!periodeMingguEdited) {
            document.getElementById('inputPeriodeMinggu').value = 'Mutasi ' + bestUpload.per_lbl;
        }
        setAutoAkunKasDisplay(true, coaLbl, 'Otomatis dari Mutasi');
        renderMutasiSectionUI(matchedUploads, bestUpload);
        updatePhysicalCardMode();
        refreshMutasiSaldoIfSelected();
    } else {
        if (!periodeMingguEdited) {
            document.getElementById('inputPeriodeMinggu').value = DEFAULT_WEEK_LABEL;
        }
        setSaldoBukuLock(false, '');
        if (!forceManualMode && document.getElementById('saldoBuku').readOnly === false && resetToAuto) {
            document.getElementById('saldoBuku').value = '0';
        }
        if (branchCoas.length === 1) {
            var singleCoa = branchCoas[0];
            setAutoAkunKasDisplay(true, '[' + singleCoa.kode_akun + '] ' + singleCoa.nama_akun, 'Otomatis Cabang');
        } else {
            setAutoAkunKasDisplay(false);
        }
        renderMutasiSectionUI(matchedUploads, null);
        rebuildBudgetSelect(cabId, 0, document.getElementById('inputTanggalOpname').value || '', '');
        updatePhysicalCardMode();
        calculateDenominations();
    }
}

function onTanggalOpnameChange() {
    // Jangan mengalihkan file mutasi yang sedang dipilih pengaju saat tanggal opname diubah;
    // cukup perbarui saldo posisi sesuai tanggal opname pada mutasi tersebut.
    refreshMutasiSaldoIfSelected();
}

function handleAkunKasChange() {
    updatePhysicalCardMode();

    var sel = document.getElementById('selectAkunKas');
    var mutSel = document.getElementById('selectMutasiUpload');
    if (!forceManualMode && sel.value && (!mutSel.value || mutSel.value === '0')) {
        for (var i = 0; i < mutSel.options.length; i++) {
            if (mutSel.options[i].getAttribute('data-id-coa') === sel.value) {
                mutSel.value = mutSel.options[i].value;
                onMutasiUploadChange();
                return;
            }
        }
    }
    calculateDenominations();
}

function onMutasiUploadChange() {
    var cabId = parseInt(document.getElementById('selectCabangOpname').value, 10) || 0;
    var mutSel = document.getElementById('selectMutasiUpload');
    var idUpload = parseInt(mutSel.value, 10) || 0;
    var matchedUploads = cabId > 0 ? ALL_MUTASI_UPLOADS.filter(u => u.eff_cab === cabId) : ALL_MUTASI_UPLOADS.slice();

    if (idUpload <= 0) {
        forceManualMode = (matchedUploads.length > 0);
        setSaldoBukuLock(false, '<i class="fas fa-pen mr-1"></i> Input manual (tidak terhubung ke upload mutasi).');
        var branchCoas = cabId > 0 ? ALL_COAS.filter(c => c.eff_cab === cabId) : [];
        if (branchCoas.length === 1) {
            setAutoAkunKasDisplay(true, '[' + branchCoas[0].kode_akun + '] ' + branchCoas[0].nama_akun, 'Otomatis Cabang');
        } else {
            setAutoAkunKasDisplay(false);
        }
        renderMutasiSectionUI(matchedUploads, null);
        rebuildBudgetSelect(cabId, 0, document.getElementById('inputTanggalOpname').value || '', '');
        updatePhysicalCardMode();
        calculateDenominations();
        return;
    }

    forceManualMode = false;
    var activeUpload = ALL_MUTASI_UPLOADS.find(u => u.id_upload === idUpload) || null;
    var opt = mutSel.options[mutSel.selectedIndex];
    var coaId = parseInt(opt.getAttribute('data-id-coa') || '0', 10);
    var uploadCabId = parseInt(opt.getAttribute('data-id-cabang') || '0', 10);

    if (uploadCabId > 0 && cabId !== uploadCabId) {
        var cabSel = document.getElementById('selectCabangOpname');
        if (cabSel.querySelector('option[value="' + uploadCabId + '"]')) {
            cabSel.value = String(uploadCabId);
            cabId = uploadCabId;
            matchedUploads = ALL_MUTASI_UPLOADS.filter(u => u.eff_cab === cabId);
        }
    }

    if (coaId > 0) {
        rebuildCoaSelect(cabId, coaId);
        var coaSel = document.getElementById('selectAkunKas');
        var coaOpt = coaSel.selectedIndex >= 0 ? coaSel.options[coaSel.selectedIndex] : null;
        var coaLbl = (coaOpt && coaOpt.value) ? coaOpt.textContent : (activeUpload ? activeUpload.akun_lbl : '-');
        setAutoAkunKasDisplay(true, coaLbl, 'Otomatis dari Mutasi');
    }
    if (activeUpload && !periodeMingguEdited) {
        document.getElementById('inputPeriodeMinggu').value = 'Mutasi ' + activeUpload.per_lbl;
    }
    rebuildBudgetSelect(
        cabId,
        activeUpload ? (activeUpload.id_budget || 0) : 0,
        activeUpload ? activeUpload.periode_awal : (document.getElementById('inputTanggalOpname').value || ''),
        (activeUpload && activeUpload.id_budget) ? 'Otomatis dari Mutasi' : ''
    );

    renderMutasiSectionUI(matchedUploads, activeUpload);
    updatePhysicalCardMode();
    refreshMutasiSaldoIfSelected();
}

function refreshMutasiSaldoIfSelected() {
    var mutSel = document.getElementById('selectMutasiUpload');
    var idUpload = parseInt(mutSel.value, 10) || 0;
    if (idUpload <= 0) return;

    var tgl = document.getElementById('inputTanggalOpname').value || '';
    document.getElementById('mutasiSaldoHint').innerHTML = '<i class="fas fa-spinner fa-spin mr-1"></i> Mengambil saldo mutasi...';

    $.getJSON('get_mutasi_saldo.php', { id_upload: idUpload, tanggal: tgl }, function(resp) {
        if (resp && resp.success && resp.data) {
            var d = resp.data;
            var rounded = Math.round(parseFloat(d.saldo) || 0);
            document.getElementById('saldoBuku').value = new Intl.NumberFormat('id-ID').format(rounded);
            setSaldoBukuLock(true, '<i class="fas fa-link mr-1 text-primary"></i> Otomatis dari ' + d.no_upload);
            document.getElementById('mutasiSaldoHint').innerHTML =
                '<span class="text-success font-weight-bold"><i class="fas fa-check-circle mr-1"></i> ' + escapeHtml(d.keterangan_saldo) + ' — Saldo: Rp ' + escapeHtml(d.saldo_formatted) + '</span>';
            calculateDenominations();
        } else {
            setSaldoBukuLock(false, '');
            document.getElementById('mutasiSaldoHint').innerHTML = '<span class="text-danger">Gagal memuat saldo mutasi.</span>';
        }
    }).fail(function() {
        setSaldoBukuLock(false, '');
        document.getElementById('mutasiSaldoHint').innerHTML = '<span class="text-danger">Gagal memuat saldo mutasi.</span>';
    });
}

function formatRupiahInput(input) {
    let val = input.value.replace(/[^0-9]/g, '');
    if (val === '') {
        input.value = '0';
        return;
    }
    input.value = new Intl.NumberFormat('id-ID').format(val);
}

function calculateDenominations() {
    const sel = document.getElementById('selectAkunKas');
    const opt = sel.selectedIndex >= 0 ? sel.options[sel.selectedIndex] : null;
    const isBank = opt && opt.getAttribute('data-is-bank') === '1';

    let totalFisik = 0;
    if (isBank) {
        const raw = document.getElementById('saldoFisikBank').value.replace(/\./g, '');
        totalFisik = parseFloat(raw) || 0;
    } else {
        const inputs = document.querySelectorAll('.denom-input');
        inputs.forEach(inp => {
            const qty = parseInt(inp.value) || 0;
            const val = parseInt(inp.getAttribute('data-value')) || 0;
            const sub = qty * val;
            totalFisik += sub;
            const subEl = document.getElementById('sub_' + inp.id);
            if (subEl) {
                subEl.textContent = 'Rp ' + new Intl.NumberFormat('id-ID').format(sub);
            }
        });
    }
}

function resetDenominations() {
    document.querySelectorAll('.denom-input').forEach(inp => inp.value = 0);
    calculateDenominations();
}

$(document).ready(function() {
    onCabangChange(true);
});
</script>
</body>
</html>
