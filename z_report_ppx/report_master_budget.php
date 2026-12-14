<?php
require_once __DIR__ . '/../dist/config/config.php';
require_once __DIR__ . '/../dist/config/auth_helper.php';

$auth = new AuthHelper($conn);
if (!$auth->isLoggedIn()) {
    header("Location: ../login.php");
    exit();
}
$auth->requirePermission('report_ppx', 'read');

$daftar_bulan = [
    1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
    5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
    9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember'
];

$filter_bulan = isset($_GET['bulan']) ? trim($_GET['bulan']) : 'all';
$filter_tahun = isset($_GET['tahun']) ? (int)$_GET['tahun'] : (int)date('Y');
$filter_kat   = isset($_GET['kategori']) ? trim($_GET['kategori']) : '';

$where = ["1=1"];
if ($filter_tahun > 0) {
    $where[] = "(mb.periode_tahun = $filter_tahun OR YEAR(mb.tanggal) = $filter_tahun)";
}
if ($filter_bulan !== '' && $filter_bulan !== 'all') {
    $bln_i = (int)$filter_bulan;
    $where[] = "(mb.periode_bulan = $bln_i OR (mb.periode_bulan IS NULL AND MONTH(mb.tanggal) = $bln_i))";
}
if ($filter_kat !== '') {
    $where[] = "mb.kategori = '" . mysqli_real_escape_string($conn, $filter_kat) . "'";
}
$where_sql = implode(' AND ', $where);

$sql = "
    SELECT mb.*,
           u.nama_user AS creator_name,
           COUNT(pb.id_budget) AS jml_pengajuan,
           COALESCE(SUM(COALESCE(NULLIF(pb.approved_allocation, 0), pb.total_allocation)), 0) AS total_pengajuan_terhubung,
           COALESCE(SUM(pb.total_used), 0) AS total_realisasi_terpakai
    FROM master_budget mb
    LEFT JOIN user_dfm u ON mb.created_by = u.id_user
    LEFT JOIN ppx_monthly_budget pb ON pb.master_id = mb.master_id
    WHERE $where_sql
    GROUP BY mb.master_id
    ORDER BY mb.tanggal DESC, mb.created_at DESC
";
$res = mysqli_query($conn, $sql);
if (!$res) {
    die("Query Error: " . mysqli_error($conn));
}

$rows = [];
$sum_in = 0.0;
$sum_out = 0.0;
$sum_bal = 0.0;
while ($r = mysqli_fetch_assoc($res)) {
    $rows[] = $r;
    $sum_in  += (float)$r['amount_in'];
    $sum_out += (float)$r['amount_out'];
    $sum_bal += (float)$r['balance'];
}

$tahun_set = [(int)date('Y'), (int)date('Y') + 1];
$yq = mysqli_query($conn, "SELECT DISTINCT COALESCE(periode_tahun, YEAR(tanggal)) AS thn FROM master_budget");
if ($yq) while ($y = mysqli_fetch_assoc($yq)) if ($y['thn']) $tahun_set[] = (int)$y['thn'];
$list_tahun = array_values(array_unique($tahun_set));
rsort($list_tahun);
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Laporan Master Anggaran - DF GROUP</title>
    <link rel="icon" href="../assets/img/dua.png" type="image/png">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <link rel="stylesheet" href="../assets/plugins/datatables/datatables.min.css">
    <style>
        .stat-card { border-radius: 10px; border: 1px solid #e2e8f0; background: #fff; padding: 14px 18px; }
        .stat-lbl  { font-size: 11.5px; font-weight: 700; text-transform: uppercase; color: #64748b; }
        .stat-val  { font-size: 18px; font-weight: 800; margin-top: 4px; }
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
            <div class="page-header">
                <div class="row align-items-center">
                    <div class="col">
                        <h3 class="page-title font-weight-bold text-dark">
                            <i class="fas fa-coins text-primary mr-2"></i> Laporan Master Anggaran
                        </h3>
                        <ul class="breadcrumb">
                            <li class="breadcrumb-item"><a href="../index.php">Dashboard</a></li>
                            <li class="breadcrumb-item active">Laporan Master Anggaran</li>
                        </ul>
                    </div>
                    <div class="col-auto">
                        <a href="export_excel_master.php?<?= http_build_query($_GET) ?>" target="_blank" class="btn btn-success btn-sm font-weight-bold">
                            <i class="fas fa-file-excel mr-1"></i> Export Excel
                        </a>
                    </div>
                </div>
            </div>

            <!-- Filter Card -->
            <div class="card border-0 shadow-sm mb-3">
                <div class="card-body py-3">
                    <form method="GET" action="report_master_budget.php" class="form-row align-items-end">
                        <div class="col-md-3 col-sm-6 mb-2">
                            <label class="small font-weight-bold mb-1">Bulan Periode</label>
                            <select name="bulan" class="form-control form-control-sm">
                                <option value="all" <?= $filter_bulan === 'all' ? 'selected' : '' ?>>-- Semua Bulan --</option>
                                <?php foreach ($daftar_bulan as $num => $nm): ?>
                                    <option value="<?= $num ?>" <?= ($filter_bulan !== 'all' && (int)$filter_bulan === $num) ? 'selected' : '' ?>><?= $nm ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-2 col-sm-6 mb-2">
                            <label class="small font-weight-bold mb-1">Tahun</label>
                            <select name="tahun" class="form-control form-control-sm">
                                <option value="0" <?= $filter_tahun === 0 ? 'selected' : '' ?>>Semua Tahun</option>
                                <?php foreach ($list_tahun as $thn): ?>
                                    <option value="<?= $thn ?>" <?= $filter_tahun === $thn ? 'selected' : '' ?>><?= $thn ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-4 col-sm-6 mb-2">
                            <label class="small font-weight-bold mb-1">Kategori Anggaran</label>
                            <select name="kategori" class="form-control form-control-sm">
                                <option value="">-- Semua Kategori --</option>
                                <?php foreach (['Kas Kecil', 'Kas Besar', 'Kas Besar BCA'] as $k): ?>
                                    <option value="<?= $k ?>" <?= $filter_kat === $k ? 'selected' : '' ?>><?= $k ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-3 col-sm-6 mb-2 d-flex" style="gap: 6px;">
                            <button type="submit" class="btn btn-primary btn-sm flex-fill font-weight-bold">
                                <i class="fas fa-filter mr-1"></i> Filter
                            </button>
                            <a href="report_master_budget.php" class="btn btn-light border btn-sm" title="Reset"><i class="fas fa-undo"></i></a>
                        </div>
                    </form>
                </div>
            </div>

            <!-- Summary Cards -->
            <div class="row mb-3">
                <div class="col-md-4 mb-2">
                    <div class="stat-card">
                        <div class="stat-lbl">Total Dana Master Masuk</div>
                        <div class="stat-val text-primary">Rp <?= number_format($sum_in, 0, ',', '.') ?></div>
                    </div>
                </div>
                <div class="col-md-4 mb-2">
                    <div class="stat-card">
                        <div class="stat-lbl">Total Dana Terpakai</div>
                        <div class="stat-val text-danger">Rp <?= number_format($sum_out, 0, ',', '.') ?></div>
                    </div>
                </div>
                <div class="col-md-4 mb-2">
                    <div class="stat-card">
                        <div class="stat-lbl">Total Sisa Saldo Master</div>
                        <div class="stat-val text-success">Rp <?= number_format($sum_bal, 0, ',', '.') ?></div>
                    </div>
                </div>
            </div>

            <!-- Table -->
            <div class="card border-0 shadow-sm">
                <div class="card-body p-3">
                    <table id="masterReportTable" class="table table-striped table-hover table-sm mb-0" style="width:100%">
                        <thead class="thead-light">
                            <tr>
                                <th>No</th>
                                <th>Master ID</th>
                                <th>Periode</th>
                                <th>Tanggal</th>
                                <th>Kategori</th>
                                <th>Deskripsi</th>
                                <th class="text-right">Dana Master (Rp)</th>
                                <th class="text-right">Pengajuan Terhubung</th>
                                <th class="text-right">Realisasi Terpakai</th>
                                <th class="text-right">Sisa Saldo</th>
                                <th>Dibuat Oleh</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php $no = 1; foreach ($rows as $r):
                                $p_m = (int)($r['periode_bulan'] ?: date('n', strtotime($r['tanggal'])));
                                $p_y = (int)($r['periode_tahun'] ?: date('Y', strtotime($r['tanggal'])));
                            ?>
                            <tr>
                                <td><?= $no++ ?></td>
                                <td class="font-weight-bold text-primary"><?= htmlspecialchars($r['master_id']) ?></td>
                                <td><?= ($daftar_bulan[$p_m] ?? '-') . ' ' . $p_y ?></td>
                                <td><?= date('d/m/Y', strtotime($r['tanggal'])) ?></td>
                                <td><span class="badge badge-info"><?= htmlspecialchars($r['kategori'] ?: '-') ?></span></td>
                                <td><?= htmlspecialchars($r['description'] ?: '-') ?></td>
                                <td class="text-right font-weight-bold text-primary">Rp <?= number_format((float)$r['amount_in'], 0, ',', '.') ?></td>
                                <td class="text-right">
                                    Rp <?= number_format((float)$r['total_pengajuan_terhubung'], 0, ',', '.') ?>
                                    <div class="small text-muted"><?= (int)$r['jml_pengajuan'] ?> paket</div>
                                </td>
                                <td class="text-right font-weight-bold" style="color:#b45309;">Rp <?= number_format((float)$r['total_realisasi_terpakai'], 0, ',', '.') ?></td>
                                <td class="text-right font-weight-bold text-success">Rp <?= number_format((float)$r['balance'], 0, ',', '.') ?></td>
                                <td><?= htmlspecialchars($r['creator_name'] ?: ($r['created_by'] ?: '-')) ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
        <?php if ($layout_dir && file_exists($layout_dir . '/footer.php')) include $layout_dir . '/footer.php'; ?>
    <script src="../assets/plugins/datatables/datatables.min.js"></script>
    <script>
        $(document).ready(function() {
            if ($.fn.DataTable) {
                $('#masterReportTable').DataTable({
                    pageLength: 25,
                    ordering: false,
                    dom: "<'row align-items-center mb-2'<'col-sm-12 col-md-6'l><'col-sm-12 col-md-6'f>><'table-responsive'tr><'row align-items-center mt-2'<'col-sm-12 col-md-5'i><'col-sm-12 col-md-7'p>>",
                    language: {
                        lengthMenu: "Tampilkan _MENU_ data",
                        search: "Cari:",
                        emptyTable: "Belum ada data Master Anggaran pada filter ini",
                        zeroRecords: "Data tidak ditemukan",
                        info: "Menampilkan _START_ - _END_ dari _TOTAL_ data",
                        infoEmpty: "Tidak ada data",
                        paginate: { next: "&raquo;", previous: "&laquo;" }
                    }
                });
            }
        });
    </script>
</body>
</html>
