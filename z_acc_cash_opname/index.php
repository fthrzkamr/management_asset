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
$auth->requirePermission('acc_cash_opname', 'read');

init_acc_fase3_db($conn);
init_ppx_fase2_db($conn);

$user_id    = (int)$_SESSION['id_user'];
$is_admin   = $auth->isSuperAdmin();
$has_global = cash_opname_has_global_access($auth);
$user_cab   = cash_opname_get_user_cabang_ppx($conn, $user_id);

$filter_cabang = isset($_GET['cabang']) ? (int)$_GET['cabang'] : 0;
$filter_status = trim($_GET['status'] ?? '');
$filter_month  = trim($_GET['bulan'] ?? date('Y-m'));

$where = ["1=1"];
if (!$has_global && $user_cab !== null) {
    $cid = (int)$user_cab['id_cabang_ppx'];
    $where[] = "(co.id_cabang_ppx = $cid OR co.created_by = $user_id)";
    $filter_cabang = $cid;
} elseif (!$has_global) {
    $where[] = "co.created_by = $user_id";
}
if ($filter_cabang > 0) {
    $where[] = "co.id_cabang_ppx = $filter_cabang";
}
if (!empty($filter_status)) {
    $where[] = "co.status = '" . mysqli_real_escape_string($conn, $filter_status) . "'";
}
if (!empty($filter_month)) {
    $where[] = "DATE_FORMAT(co.tanggal_opname, '%Y-%m') = '" . mysqli_real_escape_string($conn, $filter_month) . "'";
}
$where_sql = implode(' AND ', $where);

// List Opnames
$opnames_q = mysqli_query($conn, "
    SELECT co.*, pmc.nama_cabang, pmc.kode_cabang,
           u1.nama_user AS pembuat, u2.nama_user AS approver,
           jh.no_jurnal,
           mu.no_upload AS mutasi_no_upload,
           kc.kode_akun AS coa_kode, kc.nama_akun AS coa_nama
    FROM acc_cash_opname co
    JOIN ppx_master_cabang pmc ON co.id_cabang_ppx = pmc.id_cabang_ppx
    LEFT JOIN acc_coa kc ON co.id_coa_kas = kc.id_coa
    LEFT JOIN acc_mutasi_upload mu ON co.id_mutasi_upload = mu.id_upload
    LEFT JOIN user_dfm u1 ON co.created_by = u1.id_user
    LEFT JOIN user_dfm u2 ON co.approved_by = u2.id_user
    LEFT JOIN acc_jurnal_header jh ON co.id_jurnal_penyesuaian = jh.id_jurnal
    WHERE $where_sql
    ORDER BY co.tanggal_opname DESC, co.id_opname DESC
");

$opnames = [];
$cnt_klop = 0;
$cnt_kurang = 0;
$cnt_lebih = 0;

if ($opnames_q) {
    while ($r = mysqli_fetch_assoc($opnames_q)) {
        $opnames[] = $r;
        $sel = (float)$r['selisih'];
        if (abs($sel) < 0.01) {
            $cnt_klop++;
        } elseif ($sel < 0) {
            $cnt_kurang++;
        } else {
            $cnt_lebih++;
        }
    }
}

// Master Cabang untuk filter
$cab_where = "status = 'Aktif'";
if (!$has_global && $user_cab !== null) {
    $cab_where .= " AND id_cabang_ppx = " . (int)$user_cab['id_cabang_ppx'];
}
$cabang_list_q = mysqli_query($conn, "SELECT id_cabang_ppx, kode_cabang, nama_cabang FROM ppx_master_cabang WHERE $cab_where ORDER BY nama_cabang ASC");
$cabang_options = [];
if ($cabang_list_q) {
    while ($c = mysqli_fetch_assoc($cabang_list_q)) $cabang_options[] = $c;
}

// Daftar Mutasi Rekening Cabang (Read-Only untuk pengecekan pengaju cabang)
if ($has_global) {
    $mutasi_uploads = cash_opname_get_mutasi_uploads($conn, null);
    if ($filter_cabang > 0) {
        $mutasi_uploads = array_values(array_filter($mutasi_uploads, function($mu) use ($cabang_options, $filter_cabang) {
            $haystack = trim(($mu['nama_akun'] ?? '') . ' ' . ($mu['nama_kas_cabang'] ?? '') . ' ' . ($mu['peruntukan'] ?? ''));
            $eff_cab = cash_opname_resolve_cabang_id(
                $cabang_options,
                (int)($mu['id_cabang_ppx'] ?: ($mu['coa_id_cabang_ppx'] ?? 0)),
                $haystack
            );
            return $eff_cab === $filter_cabang;
        }));
    }
} elseif ($user_cab !== null) {
    $mutasi_uploads = cash_opname_get_mutasi_uploads($conn, $user_cab);
} else {
    $mutasi_uploads = [];
}
$pending_mutasi_uploads = array_values(array_filter($mutasi_uploads, function($mu) {
    return empty($mu['linked_id_opname']);
}));
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Cash Opname Mingguan – Accounting PT DFM</title>
    <link rel="icon" href="../assets/img/dua.png" type="image/png">
    <?php $layout_dir = realpath(__DIR__ . '/../layouts'); ?>
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <style>
        .stat-card { border-radius: 10px; border: 1px solid #e2e8f0; background: #fff; padding: 18px 20px; }
        .stat-label { font-size: 12px; font-weight: 700; text-transform: uppercase; color: #64748b; }
        .stat-val { font-size: 24px; font-weight: 800; color: #0f172a; margin-top: 4px; }
        .badge-klop { background-color: #dcfce7; color: #15803d; font-weight: 700; font-size: 12px; padding: 5px 10px; border-radius: 6px; }
        .badge-kurang { background-color: #fee2e2; color: #b91c1c; font-weight: 700; font-size: 12px; padding: 5px 10px; border-radius: 6px; }
        .badge-lebih { background-color: #dbeafe; color: #1d4ed8; font-weight: 700; font-size: 12px; padding: 5px 10px; border-radius: 6px; }
        .table-co th { background: #f8fafc; font-size: 13px; font-weight: 700; color: #334155; }
        .table-co td { font-size: 13.5px; vertical-align: middle; }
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
                    <div class="col-sm-8">
                        <h3 class="page-title text-dark font-weight-bold">
                            <i class="fas fa-coins text-warning mr-2"></i> Cash Opname (CO) Mingguan
                        </h3>
                        <ul class="breadcrumb bg-transparent p-0 mb-0">
                            <li class="breadcrumb-item"><a href="../index.php">Dashboard</a></li>
                            <li class="breadcrumb-item active">Akuntansi</li>
                            <li class="breadcrumb-item active">Cash Opname</li>
                        </ul>
                    </div>
                    <div class="col-sm-4 text-right">
                        <?php if ($auth->hasPermission('acc_cash_opname', 'create')): ?>
                        <a href="create.php" class="btn btn-primary font-weight-bold shadow-sm">
                            <i class="fas fa-plus mr-1"></i> Buat Cash Opname Baru
                        </a>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <!-- Flash Alert -->
            <?php if (isset($_SESSION['success'])): ?>
                <div class="alert alert-success alert-dismissible fade show" role="alert">
                    <i class="fas fa-check-circle mr-1"></i> <?= $_SESSION['success'] ?>
                    <button type="button" class="close" data-dismiss="alert">&times;</button>
                </div>
                <?php unset($_SESSION['success']); ?>
            <?php endif; ?>
            <?php if (isset($_SESSION['error'])): ?>
                <div class="alert alert-danger alert-dismissible fade show" role="alert">
                    <i class="fas fa-exclamation-triangle mr-1"></i> <?= $_SESSION['error'] ?>
                    <button type="button" class="close" data-dismiss="alert">&times;</button>
                </div>
                <?php unset($_SESSION['error']); ?>
            <?php endif; ?>

            <?php if (!empty($pending_mutasi_uploads)): ?>
            <div class="alert border-warning bg-white shadow-sm mb-4" style="border-left: 4px solid #f59e0b; border-radius:10px;">
                <div class="d-flex flex-wrap justify-content-between align-items-center mb-2" style="gap:8px;">
                    <div class="font-weight-bold text-dark">
                        <i class="fas fa-bell text-warning mr-1"></i>
                        Ada <?= count($pending_mutasi_uploads) ?> Mutasi Rekening yang Belum Di-Cash Opname
                    </div>
                    <small class="text-muted">Urut dari periode terlama agar mutasi sebelumnya tidak terlewat/ketiban.</small>
                </div>
                <div class="d-flex flex-column" style="gap:6px;">
                    <?php foreach ($pending_mutasi_uploads as $pm):
                        $pm_akun = !empty($pm['nama_akun']) ? ($pm['kode_akun'] . ' - ' . $pm['nama_akun']) : ($pm['nama_kas_cabang'] ?: '-');
                        $pm_per  = date('d M Y', strtotime($pm['periode_awal'])) . ' - ' . date('d M Y', strtotime($pm['periode_akhir']));
                    ?>
                    <div class="d-flex flex-wrap align-items-center justify-content-between bg-light rounded px-3 py-2 border" style="gap:8px;">
                        <div class="small">
                            <span class="badge badge-warning text-dark mr-1">Belum Opname</span>
                            <strong><?= htmlspecialchars($pm['no_upload']) ?></strong>
                            <span class="text-dark ml-1"><?= htmlspecialchars($pm_akun) ?></span>
                            <span class="text-muted ml-2">Periode: <?= htmlspecialchars($pm_per) ?></span>
                            <span class="text-primary font-weight-bold ml-2">Saldo Akhir: Rp <?= number_format((float)$pm['saldo_akhir'], 0, ',', '.') ?></span>
                        </div>
                        <div class="d-flex align-items-center" style="gap:6px;">
                            <button type="button" class="btn btn-sm btn-outline-secondary font-weight-bold" onclick="openMutasiDetailModal(<?= (int)$pm['id_upload'] ?>)">
                                <i class="fas fa-list-alt mr-1"></i> Rincian
                            </button>
                            <?php if ($auth->hasPermission('acc_cash_opname', 'create')): ?>
                            <a href="create.php?id_mutasi_upload=<?= (int)$pm['id_upload'] ?>" class="btn btn-sm btn-primary font-weight-bold">
                                <i class="fas fa-clipboard-check mr-1"></i> Opname Sekarang
                            </a>
                            <?php endif; ?>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endif; ?>

            <!-- Stats Bar -->
            <div class="row mb-4">
                <div class="col-md-3 col-6 mb-2">
                    <div class="stat-card">
                        <div class="stat-label"><i class="fas fa-clipboard-check mr-1 text-primary"></i> Total Pemeriksaan</div>
                        <div class="stat-val"><?= count($opnames) ?></div>
                    </div>
                </div>
                <div class="col-md-3 col-6 mb-2">
                    <div class="stat-card">
                        <div class="stat-label"><i class="fas fa-check-circle mr-1 text-success"></i> Kas Klop (Rp 0)</div>
                        <div class="stat-val text-success"><?= $cnt_klop ?></div>
                    </div>
                </div>
                <div class="col-md-3 col-6 mb-2">
                    <div class="stat-card">
                        <div class="stat-label"><i class="fas fa-arrow-down mr-1 text-danger"></i> Selisih Kurang</div>
                        <div class="stat-val text-danger"><?= $cnt_kurang ?></div>
                    </div>
                </div>
                <div class="col-md-3 col-6 mb-2">
                    <div class="stat-card">
                        <div class="stat-label"><i class="fas fa-arrow-up mr-1 text-info"></i> Selisih Lebih</div>
                        <div class="stat-val text-info"><?= $cnt_lebih ?></div>
                    </div>
                </div>
            </div>

            <!-- Filter Bar -->
            <div class="card border-0 shadow-sm mb-4" style="border-radius:10px;">
                <div class="card-body py-3">
                    <form method="GET" action="index.php" class="row align-items-center">
                        <div class="col-md-4 col-sm-6 mb-2 mb-md-0">
                            <label class="small font-weight-bold text-muted mb-1">Filter Cabang</label>
                            <select name="cabang" class="form-control form-control-sm" onchange="this.form.submit()">
                                <?php if ($has_global): ?>
                                    <option value="0">-- Semua Cabang --</option>
                                <?php endif; ?>
                                <?php foreach ($cabang_options as $cb): ?>
                                    <option value="<?= $cb['id_cabang_ppx'] ?>" <?= ($filter_cabang == $cb['id_cabang_ppx']) ? 'selected' : '' ?>>
                                        [<?= $cb['kode_cabang'] ?>] <?= htmlspecialchars($cb['nama_cabang']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-3 col-sm-6 mb-2 mb-md-0">
                            <label class="small font-weight-bold text-muted mb-1">Bulan Opname</label>
                            <input type="month" name="bulan" class="form-control form-control-sm" value="<?= htmlspecialchars($filter_month) ?>" onchange="this.form.submit()">
                        </div>
                        <div class="col-md-3 col-sm-6 mb-2 mb-md-0">
                            <label class="small font-weight-bold text-muted mb-1">Status Opname</label>
                            <select name="status" class="form-control form-control-sm" onchange="this.form.submit()">
                                <option value="">-- Semua Status --</option>
                                <option value="Draft" <?= ($filter_status === 'Draft') ? 'selected' : '' ?>>Draft</option>
                                <option value="Disetujui" <?= ($filter_status === 'Disetujui') ? 'selected' : '' ?>>Disetujui</option>
                            </select>
                        </div>
                        <div class="col-md-2 col-sm-6 text-right">
                            <label class="small d-block mb-1">&nbsp;</label>
                            <a href="index.php" class="btn btn-sm btn-light border" title="Reset Filter"><i class="fas fa-undo"></i> Reset</a>
                        </div>
                    </form>
                </div>
            </div>

            <!-- Table Card -->
            <div class="card border-0 shadow-sm" style="border-radius:10px;">
                <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center border-bottom">
                    <h5 class="card-title font-weight-bold mb-0 text-dark">
                        Riwayat Pemeriksaan Fisik Kas (<?= count($opnames) ?> Laporan)
                    </h5>
                    <span class="badge badge-light border">Periode <?= date('F Y', strtotime($filter_month . '-01')) ?></span>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-hover mb-0 table-co">
                            <thead>
                                <tr>
                                    <th width="15%">No Opname</th>
                                    <th width="10%">Tanggal</th>
                                    <th width="14%">Cabang & Periode</th>
                                    <th width="13%" class="text-right">Saldo Buku</th>
                                    <th width="13%" class="text-right">Fisik Kas</th>
                                    <th width="14%" class="text-center">Hasil Selisih</th>
                                    <th width="12%">Pemeriksa</th>
                                    <th width="9%" class="text-center">Aksi</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($opnames)): ?>
                                    <tr>
                                        <td colspan="8" class="text-center py-5 text-muted">
                                            <i class="fas fa-coins fa-3x mb-3 text-secondary d-block"></i>
                                            Belum ada laporan cash opname pada periode ini.
                                        </td>
                                    </tr>
                                <?php else: ?>
                                    <?php foreach ($opnames as $co): 
                                        $sel = (float)$co['selisih'];
                                    ?>
                                    <tr>
                                        <td class="font-weight-bold text-dark">
                                            <a href="detail.php?id=<?= $co['id_opname'] ?>" class="text-primary">
                                                <?= htmlspecialchars($co['no_opname']) ?>
                                            </a>
                                            <?php if (!empty($co['no_jurnal'])): ?>
                                                <br><span class="badge badge-info" title="Jurnal Penyesuaian"><i class="fas fa-book mr-1"></i><?= $co['no_jurnal'] ?></span>
                                            <?php endif; ?>
                                        </td>
                                        <td><?= date('d/m/Y', strtotime($co['tanggal_opname'])) ?></td>
                                        <td>
                                            <strong><?= htmlspecialchars($co['nama_cabang']) ?></strong>
                                            <br><small class="text-muted"><?= htmlspecialchars($co['periode_minggu']) ?></small>
                                            <?php if (!empty($co['coa_nama'])): ?>
                                                <br><small class="text-primary font-weight-bold"><?= htmlspecialchars($co['coa_kode'] . ' - ' . $co['coa_nama']) ?></small>
                                            <?php endif; ?>
                                            <?php if (!empty($co['mutasi_no_upload'])): ?>
                                                <br><small class="text-success font-monospace"><i class="fas fa-link mr-1"></i><?= htmlspecialchars($co['mutasi_no_upload']) ?></small>
                                            <?php endif; ?>
                                        </td>
                                        <td class="text-right font-weight-bold text-dark">
                                            Rp <?= number_format((float)$co['saldo_buku'], 0, ',', '.') ?>
                                        </td>
                                        <td class="text-right font-weight-bold text-primary">
                                            Rp <?= number_format((float)$co['saldo_fisik'], 0, ',', '.') ?>
                                        </td>
                                        <td class="text-center">
                                            <?php if (abs($sel) < 0.01): ?>
                                                <span class="badge-klop"><i class="fas fa-check mr-1"></i> Klop (Rp 0)</span>
                                            <?php elseif ($sel < 0): ?>
                                                <span class="badge-kurang"><i class="fas fa-minus-circle mr-1"></i> Kurang Rp <?= number_format(abs($sel), 0, ',', '.') ?></span>
                                            <?php else: ?>
                                                <span class="badge-lebih"><i class="fas fa-plus-circle mr-1"></i> Lebih Rp <?= number_format($sel, 0, ',', '.') ?></span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?= htmlspecialchars($co['petugas_opname']) ?>
                                            <?php if (!empty($co['saksi_opname'])): ?>
                                                <br><small class="text-muted">Saksi: <?= htmlspecialchars($co['saksi_opname']) ?></small>
                                            <?php endif; ?>
                                        </td>
                                        <td class="text-center">
                                            <div class="d-flex justify-content-center" style="gap: 4px;">
                                                <a href="detail.php?id=<?= $co['id_opname'] ?>" class="btn btn-sm btn-light border text-primary" title="Lihat Rincian">
                                                    <i class="fas fa-eye"></i>
                                                </a>
                                                <a href="cetak_opname.php?id=<?= $co['id_opname'] ?>" target="_blank" class="btn btn-sm btn-light border text-secondary" title="Cetak Berita Acara">
                                                    <i class="fas fa-print"></i>
                                                </a>
                                                <?php if ($is_admin || $auth->hasPermission('acc_cash_opname', 'delete')): ?>
                                                    <a href="action.php?action=delete_opname&id=<?= $co['id_opname'] ?>" class="btn btn-sm btn-light border text-danger" title="Hapus Opname" data-confirm="Apakah Anda yakin ingin menghapus laporan Cash Opname ini?" data-confirm-type="delete">
                                                        <i class="fas fa-trash-alt"></i>
                                                    </a>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <!-- Panel Mutasi Rekening Cabang (Read-Only) -->
            <div class="card border-0 shadow-sm mt-4" style="border-radius:10px;">
                <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center border-bottom">
                    <div>
                        <h5 class="card-title font-weight-bold mb-0 text-dark">
                            <i class="fas fa-file-invoice-dollar text-primary mr-2"></i>
                            Mutasi Rekening <?= (!$has_global && $user_cab) ? 'Cabang ' . htmlspecialchars($user_cab['nama_cabang']) : 'Cabang' ?>
                            <span class="badge badge-light border ml-1"><?= count($mutasi_uploads) ?> File</span>
                        </h5>
                        <small class="text-muted">Data mutasi yang sudah diupload oleh Finance (Read-Only) sebagai dasar saldo buku Cash Opname.</small>
                    </div>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-hover mb-0 table-co">
                            <thead>
                                <tr>
                                    <th width="18%">No Upload &amp; Kas / COA</th>
                                    <th width="14%">Rentang Periode</th>
                                    <th width="16%">Bank / Rekening &amp; Peruntukan</th>
                                    <th width="11%" class="text-right">Uang Masuk</th>
                                    <th width="11%" class="text-right">Uang Keluar</th>
                                    <th width="11%" class="text-right">Saldo Akhir</th>
                                    <th width="11%" class="text-center">Status Opname</th>
                                    <th width="8%" class="text-center">Rincian</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($mutasi_uploads)): ?>
                                    <tr>
                                        <td colspan="8" class="text-center py-4 text-muted">
                                            <i class="fas fa-folder-open mr-1"></i> Belum ada data mutasi rekening yang diupload untuk cabang ini.
                                        </td>
                                    </tr>
                                <?php else: ?>
                                    <?php foreach ($mutasi_uploads as $mu):
                                        $akun_lbl = !empty($mu['nama_akun']) ? ($mu['kode_akun'] . ' - ' . $mu['nama_akun']) : ($mu['nama_kas_cabang'] ?: '-');
                                        $per_lbl  = date('d M Y', strtotime($mu['periode_awal'])) . ' - ' . date('d M Y', strtotime($mu['periode_akhir']));
                                    ?>
                                    <tr>
                                        <td>
                                            <a href="#" class="font-weight-bold text-primary" onclick="openMutasiDetailModal(<?= (int)$mu['id_upload'] ?>); return false;">
                                                <?= htmlspecialchars($mu['no_upload']) ?>
                                            </a>
                                            <br><small class="text-dark font-weight-bold"><?= htmlspecialchars($akun_lbl) ?></small>
                                        </td>
                                        <td>
                                            <span class="font-weight-bold"><?= htmlspecialchars($per_lbl) ?></span>
                                            <br><small class="text-muted"><?= number_format((int)$mu['total_rows'], 0, ',', '.') ?> transaksi</small>
                                        </td>
                                        <td>
                                            <strong><?= htmlspecialchars($mu['nama_bank'] ?: '-') ?></strong>
                                            <?= !empty($mu['nomor_rekening']) ? '<span class="text-muted">(' . htmlspecialchars($mu['nomor_rekening']) . ')</span>' : '' ?>
                                            <br><small class="text-muted"><?= htmlspecialchars($mu['peruntukan'] ?: '-') ?></small>
                                        </td>
                                        <td class="text-right font-weight-bold text-success" style="white-space:nowrap;">
                                            Rp <?= number_format((float)$mu['total_masuk'], 0, ',', '.') ?>
                                        </td>
                                        <td class="text-right font-weight-bold text-danger" style="white-space:nowrap;">
                                            Rp <?= number_format((float)$mu['total_keluar'], 0, ',', '.') ?>
                                        </td>
                                        <td class="text-right font-weight-bold text-primary" style="white-space:nowrap;">
                                            Rp <?= number_format((float)$mu['saldo_akhir'], 0, ',', '.') ?>
                                        </td>
                                        <td class="text-center">
                                            <?php if (!empty($mu['linked_id_opname'])): ?>
                                                <a href="detail.php?id=<?= (int)$mu['linked_id_opname'] ?>" class="badge badge-success px-2 py-1" title="Lihat Cash Opname terkait">
                                                    <i class="fas fa-check mr-1"></i> Sudah Opname
                                                </a>
                                                <br><small class="text-muted font-weight-bold"><?= htmlspecialchars($mu['linked_no_opname']) ?></small>
                                            <?php else: ?>
                                                <span class="badge badge-warning text-dark px-2 py-1">Belum Opname</span>
                                                <?php if ($auth->hasPermission('acc_cash_opname', 'create')): ?>
                                                    <br><a href="create.php?id_mutasi_upload=<?= (int)$mu['id_upload'] ?>" class="btn btn-xs btn-primary mt-1 font-weight-bold" style="font-size:11px; padding:2px 8px;">Opname</a>
                                                <?php endif; ?>
                                            <?php endif; ?>
                                        </td>
                                        <td class="text-center">
                                            <button type="button" class="btn btn-sm btn-outline-primary font-weight-bold" onclick="openMutasiDetailModal(<?= (int)$mu['id_upload'] ?>)">
                                                <i class="fas fa-list-alt mr-1"></i> Rincian
                                            </button>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

        </div>
    </div>
</div>

<?php
include __DIR__ . '/mutasi_detail_modal_partial.php';
if ($layout_dir && file_exists($layout_dir . '/footer.php')) include $layout_dir . '/footer.php';
?>
</body>
</html>
