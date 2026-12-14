<?php
// filepath: c:\xampp\htdocs\asset_dfm\z_report_ppx\report_all.php
require_once __DIR__ . '/../dist/config/config.php';
require_once __DIR__ . '/../dist/config/auth_helper.php';

$auth = new AuthHelper($conn);

if (!$auth->isLoggedIn()) {
    header("Location: ../login.php");
    exit();
}

// Cek permission report_ppx_all read
$auth->requirePermission('report_ppx_all', 'read');

$status_labels = [
    'Draft'         => 'Draft',
    'Leader'        => 'Menunggu Leader',
    'HR'            => 'Menunggu HRD',
    'Operasional'   => 'Menunggu Manajer Ops',
    'Kacab'         => 'Menunggu Kacab',
    'Asmen Finance' => 'Menunggu Asmen Finance',
    'Manager'       => 'Menunggu Manager Finance',
    'Finance'       => 'Menunggu Finance',
    'Direktur'      => 'Menunggu Direktur',
    'Uang Muka'     => 'Uang Muka',
    'Done'          => 'Selesai',
    'Selesai'       => 'Selesai',
    'Revisi'        => 'Revisi',
    'Ditolak'       => 'Ditolak'
];

function getPpxStatusBadge($status, $status_labels) {
    $label = htmlspecialchars($status_labels[$status] ?? $status);
    $badge_class = 'secondary';
    switch ($status) {
        case 'Selesai':
        case 'Done':
            $badge_class = 'success';
            break;
        case 'Uang Muka':
            $badge_class = 'info';
            break;
        case 'Revisi':
            $badge_class = 'warning';
            break;
        case 'Ditolak':
            $badge_class = 'danger';
            break;
        case 'Draft':
            $badge_class = 'secondary';
            break;
        default:
            $badge_class = 'primary';
            break;
    }
    return "<span class=\"badge badge-{$badge_class} badge-status\">{$label}</span>";
}

$daftar_bulan = [
    '01' => 'Januari', '02' => 'Februari', '03' => 'Maret', '04' => 'April',
    '05' => 'Mei', '06' => 'Juni', '07' => 'Juli', '08' => 'Agustus',
    '09' => 'September', '10' => 'Oktober', '11' => 'November', '12' => 'Desember'
];

$filter_bulan  = isset($_GET['bulan']) ? trim($_GET['bulan']) : date('m');
$filter_tahun  = isset($_GET['tahun']) ? trim($_GET['tahun']) : date('Y');
$filter_cabang = isset($_GET['cabang']) ? trim($_GET['cabang']) : '';
$filter_type   = isset($_GET['request_type']) ? trim($_GET['request_type']) : '';
$filter_status = isset($_GET['status']) ? trim($_GET['status']) : 'approved';

$where_clauses = ["YEAR(pr.tanggal_pengajuan) = ?"];
$params = [intval($filter_tahun)];
$types = "i";

if ($filter_bulan !== '' && $filter_bulan !== 'all') {
    $where_clauses[] = "MONTH(pr.tanggal_pengajuan) = ?";
    $params[] = intval($filter_bulan);
    $types .= "i";
}

if (!empty($filter_cabang)) {
    $where_clauses[] = "pr.cabang = ?";
    $params[] = $filter_cabang;
    $types .= "s";
}

if (!empty($filter_type)) {
    $where_clauses[] = "pr.request_type = ?";
    $params[] = $filter_type;
    $types .= "s";
}

if ($filter_status === 'approved') {
    $where_clauses[] = "pr.status IN ('Manager', 'Finance', 'Direktur', 'Uang Muka', 'Done', 'Selesai')";
} elseif ($filter_status === 'pending') {
    $where_clauses[] = "pr.status IN ('Draft', 'Leader', 'HR', 'Operasional', 'Kacab', 'Asmen Finance')";
} elseif ($filter_status !== 'all' && !empty($filter_status)) {
    $where_clauses[] = "pr.status = ?";
    $params[] = $filter_status;
    $types .= "s";
}

$where_sql = implode(" AND ", $where_clauses);

$query = "SELECT 
    pr.no_ppx,
    pr.tanggal_pengajuan,
    pr.nama_pic,
    d.nama_divisi,
    pr.cabang,
    pr.status,
    pr.request_type,
    pr.nominal_ppx,
    (SELECT SUM(total_harga) FROM ppx_request_detail WHERE no_ppx = pr.no_ppx) as nominal_detail
FROM ppx_request pr
LEFT JOIN user_dfm u ON pr.user_id = u.id_user
LEFT JOIN divisi d ON pr.divisi = d.id_divisi
WHERE $where_sql
ORDER BY pr.tanggal_pengajuan DESC, pr.no_ppx DESC";

$stmt = mysqli_prepare($conn, $query);
if (!$stmt) {
    die("Query Error: " . mysqli_error($conn));
}

mysqli_stmt_bind_param($stmt, $types, ...$params);
mysqli_stmt_execute($stmt);
$result = mysqli_stmt_get_result($stmt);

$cabang_query = "SELECT nama_cabang FROM master_cabang ORDER BY nama_cabang ASC";
$cabang_result = mysqli_query($conn, $cabang_query);

$tahun_query = "SELECT DISTINCT YEAR(tanggal_pengajuan) as tahun FROM ppx_request ORDER BY tahun DESC";
$tahun_result = mysqli_query($conn, $tahun_query);
$list_tahun = [];
if ($tahun_result) {
    while($t = mysqli_fetch_assoc($tahun_result)) {
        if($t['tahun']) $list_tahun[] = $t['tahun'];
    }
}
if(!in_array((int)date('Y'), $list_tahun)){
    $list_tahun[] = (int)date('Y');
}
if(!in_array((int)date('Y') + 1, $list_tahun)){
    $list_tahun[] = (int)date('Y') + 1;
}
$list_tahun = array_values(array_unique(array_map('intval', $list_tahun)));
rsort($list_tahun);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Report PPX Regular & Monthly - DF GROUP</title>
    <link rel="icon" href="../assets/img/dua.png" type="image/png">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <link rel="stylesheet" href="../assets/plugins/datatables/datatables.min.css">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" />
    <style>
        .badge-status { font-size: 0.8rem; padding: 5px 10px; }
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
                            <h3 class="page-title">Report PPX Regular & Monthly</h3>
                            <ul class="breadcrumb">
                                <li class="breadcrumb-item"><a href="../index.php">Dashboard</a></li>
                                <li class="breadcrumb-item active">Report PPX</li>
                            </ul>
                        </div>
                        <div class="col-auto">
                            <button type="button" class="btn btn-success btn-sm font-weight-bold" id="btnExport">
                                <i class="fas fa-file-excel mr-1"></i> Export Excel
                            </button>
                        </div>
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-12">
                        <div class="card">
                            <div class="card-header">
                                <h5 class="card-title mb-0"><i class="fas fa-filter mr-1"></i> Filter Laporan PPX</h5>
                            </div>
                            <div class="card-body">
                                <form method="GET" action="report_all.php">
                                    <div class="row align-items-end">
                                        <div class="col-md-2">
                                            <div class="form-group mb-0">
                                                <label>Bulan</label>
                                                <select class="form-control select2" name="bulan" required>
                                                    <option value="all" <?= ($filter_bulan === 'all') ? 'selected' : '' ?>>-- Semua Bulan --</option>
                                                    <?php foreach ($daftar_bulan as $num => $name): ?>
                                                        <option value="<?= $num ?>" <?= ($filter_bulan !== 'all' && str_pad($filter_bulan, 2, '0', STR_PAD_LEFT) === $num) ? 'selected' : '' ?>><?= $name ?></option>
                                                    <?php endforeach; ?>
                                                </select>
                                            </div>
                                        </div>
                                        <div class="col-md-2">
                                            <div class="form-group mb-0">
                                                <label>Tahun</label>
                                                <select class="form-control select2" name="tahun" required>
                                                    <?php foreach ($list_tahun as $thn): ?>
                                                        <option value="<?= $thn ?>" <?= ($filter_tahun == $thn) ? 'selected' : '' ?>><?= $thn ?></option>
                                                    <?php endforeach; ?>
                                                </select>
                                            </div>
                                        </div>
                                        <div class="col-md-2">
                                            <div class="form-group mb-0">
                                                <label>Cabang</label>
                                                <select class="form-control select2" name="cabang">
                                                    <option value="">-- Semua Cabang --</option>
                                                    <?php while ($c = mysqli_fetch_assoc($cabang_result)): ?>
                                                        <option value="<?= htmlspecialchars($c['nama_cabang']) ?>" <?= ($filter_cabang === $c['nama_cabang']) ? 'selected' : '' ?>><?= htmlspecialchars($c['nama_cabang']) ?></option>
                                                    <?php endwhile; ?>
                                                </select>
                                            </div>
                                        </div>
                                        <div class="col-md-2">
                                            <div class="form-group mb-0">
                                                <label>Tipe PPX</label>
                                                <select class="form-control select2" name="request_type">
                                                    <option value="">-- Semua Tipe --</option>
                                                    <option value="Regular" <?= ($filter_type === 'Regular') ? 'selected' : '' ?>>Regular</option>
                                                    <option value="Monthly_Budget" <?= ($filter_type === 'Monthly_Budget') ? 'selected' : '' ?>>Monthly Budget</option>
                                                </select>
                                            </div>
                                        </div>
                                        <div class="col-md-2">
                                            <div class="form-group mb-0">
                                                <label>Status</label>
                                                <select class="form-control select2" name="status">
                                                    <option value="approved" <?= ($filter_status === 'approved') ? 'selected' : '' ?>>Disetujui / Selesai (Default)</option>
                                                    <option value="all" <?= ($filter_status === 'all') ? 'selected' : '' ?>>-- Semua Status --</option>
                                                    <option value="pending" <?= ($filter_status === 'pending') ? 'selected' : '' ?>>Menunggu Approval</option>
                                                    <option value="Leader" <?= ($filter_status === 'Leader') ? 'selected' : '' ?>>Leader</option>
                                                    <option value="HR" <?= ($filter_status === 'HR') ? 'selected' : '' ?>>HRD</option>
                                                    <option value="Operasional" <?= ($filter_status === 'Operasional') ? 'selected' : '' ?>>Manajer Ops</option>
                                                    <option value="Kacab" <?= ($filter_status === 'Kacab') ? 'selected' : '' ?>>Kacab</option>
                                                    <option value="Asmen Finance" <?= ($filter_status === 'Asmen Finance') ? 'selected' : '' ?>>Asmen Finance</option>
                                                    <option value="Manager" <?= ($filter_status === 'Manager') ? 'selected' : '' ?>>Manager Finance</option>
                                                    <option value="Finance" <?= ($filter_status === 'Finance') ? 'selected' : '' ?>>Finance</option>
                                                    <option value="Direktur" <?= ($filter_status === 'Direktur') ? 'selected' : '' ?>>Direktur</option>
                                                    <option value="Uang Muka" <?= ($filter_status === 'Uang Muka') ? 'selected' : '' ?>>Uang Muka</option>
                                                    <option value="Selesai" <?= ($filter_status === 'Selesai') ? 'selected' : '' ?>>Selesai</option>
                                                    <option value="Revisi" <?= ($filter_status === 'Revisi') ? 'selected' : '' ?>>Revisi</option>
                                                    <option value="Ditolak" <?= ($filter_status === 'Ditolak') ? 'selected' : '' ?>>Ditolak</option>
                                                </select>
                                            </div>
                                        </div>
                                        <div class="col-md-2">
                                            <button type="submit" class="btn btn-primary btn-block"><i class="fas fa-search mr-1"></i> Tampilkan</button>
                                            <a href="report_all.php" class="btn btn-secondary btn-block mt-2"><i class="fas fa-sync mr-1"></i> Reset</a>
                                        </div>
                                    </div>
                                    <div class="row mt-2">
                                        <div class="col-12 text-muted">
                                            <small><i class="fas fa-info-circle mr-1"></i> Filter default menampilkan PPX yang telah disetujui / selesai. Pilih Status untuk melihat data draft, pending approval, atau riwayat lainnya.</small>
                                        </div>
                                    </div>
                                </form>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="row mt-3">
                    <div class="col-sm-12">
                        <div class="card table-card">
                            <div class="card-body">
                                <div class="table-responsive">
                                    <table class="table table-striped table-hover" id="reportTable" style="width:100%">
                                        <thead class="thead-light">
                                            <tr>
                                                <th style="width: 40px;">No</th>
                                                <th>No. PPX</th>
                                                <th>Tanggal</th>
                                                <th>Tipe</th>
                                                <th>Cabang</th>
                                                <th>PIC</th>
                                                <th>Divisi</th>
                                                <th class="text-right">Nominal (Rp)</th>
                                                <th>Status</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                        <?php 
                                        $no = 1;
                                        while ($row = mysqli_fetch_assoc($result)): 
                                            $raw_nom = !empty($row['nominal_detail']) ? $row['nominal_detail'] : $row['nominal_ppx'];
                                            $nominal = (float)preg_replace('/[^0-9.\-]/', '', (string)($raw_nom ?? '0'));
                                        ?>
                                            <tr>
                                                <td><?= $no++ ?></td>
                                                <td><strong><?= htmlspecialchars($row['no_ppx']) ?></strong></td>
                                                <td><?= date('d/m/Y', strtotime($row['tanggal_pengajuan'])) ?></td>
                                                <td>
                                                    <span class="badge badge-<?= $row['request_type'] === 'Regular' ? 'success' : 'info' ?> badge-sm">
                                                        <?= $row['request_type'] === 'Regular' ? 'Regular' : 'Monthly' ?>
                                                    </span>
                                                </td>
                                                <td><strong><?= htmlspecialchars($row['cabang'] ?? '-') ?></strong></td>
                                                <td><?= htmlspecialchars($row['nama_pic']) ?></td>
                                                <td><?= htmlspecialchars($row['nama_divisi'] ?? '-') ?></td>
                                                <td class="text-right font-weight-bold">Rp <?= number_format($nominal, 0, ',', '.') ?></td>
                                                <td><?= getPpxStatusBadge($row['status'], $status_labels) ?></td>
                                            </tr>
                                        <?php endwhile; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                </div>
                </div>

                <?php if ($layout_dir && file_exists($layout_dir . '/footer.php')) include $layout_dir . '/footer.php'; ?>
            </div>
        </div>
    </div>

    <script src="../assets/plugins/datatables/datatables.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>

    <script>
        $(document).ready(function() {
            $('.select2').select2({ placeholder: "-- Pilih --", allowClear: true });
            $('#reportTable').DataTable({
                "pageLength": 25,
                "language": {
                    "search": "Cari Cepat:",
                    "lengthMenu": "Tampilkan _MENU_ data",
                    "info": "Menampilkan _START_ sampai _END_ dari _TOTAL_ data",
                    "infoEmpty": "Menampilkan 0 sampai 0 dari 0 data",
                    "infoFiltered": "(difilter dari _MAX_ total data)",
                    "emptyTable": "Tidak ada data pengajuan PPX pada periode / filter ini",
                    "paginate": { "next": "&raquo;", "previous": "&laquo;" }
                }
            });

            $('#btnExport').on('click', function(){
                const url = `export_excel_all.php?bulan=<?= $filter_bulan ?>&tahun=<?= $filter_tahun ?>&cabang=<?= urlencode($filter_cabang) ?>&request_type=<?= urlencode($filter_type) ?>&status=<?= urlencode($filter_status) ?>`;
                window.open(url, '_blank');
            });
        });
    </script>
</body>
</html>
