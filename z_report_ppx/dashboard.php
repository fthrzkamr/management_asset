<?php
// filepath: c:\xampp\htdocs\asset_dfm\z_report_ppx\dashboard.php
require_once __DIR__ . '/../dist/config/config.php';
require_once __DIR__ . '/../dist/config/auth_helper.php';

// Inisialisasi auth helper
$auth = new AuthHelper($conn);

// Cek login
if (!$auth->isLoggedIn()) {
    header("Location: ../login.php");
    exit();
}

// Cek permission report_ppx read
$auth->requirePermission('report_ppx', 'read');

// Label Status Alur Approval & Anggaran Terkini
$status_labels = [
    'Draft'                 => 'Draft',
    'Pending'               => 'Menunggu Approval',
    'Leader'                => 'Menunggu Leader',
    'Asmen'                 => 'Menunggu Asmen',
    'Asmen Finance'         => 'Menunggu Asmen Finance',
    'Kacab'                 => 'Menunggu Kacab',
    'Manager'               => 'Menunggu Manager',
    'Manager Finance'       => 'Menunggu Manager Finance',
    'Manager Operasional'   => 'Menunggu Manajer Ops',
    'Finance'               => 'Menunggu Finance',
    'Finance (Realisasi)'   => 'Menunggu Realisasi Finance',
    'Direktur'              => 'Menunggu Direktur',
    'Active'                => 'Aktif',
    'Aktif'                 => 'Aktif',
    'Closed'                => 'Selesai / Tutup Buku',
    'Selesai'               => 'Selesai',
    'Archived'              => 'Diarsipkan',
    'Uang Muka'             => 'Uang Muka',
    'Revisi'                => 'Revisi',
    'Rejected'              => 'Ditolak',
    'Ditolak'               => 'Ditolak'
];

// Helper Badge Status
function getBudgetStatusBadge($status, $status_labels) {
    $label = htmlspecialchars($status_labels[$status] ?? $status);
    $badge_class = 'secondary';
    switch ($status) {
        case 'Active':
        case 'Aktif':
            $badge_class = 'success';
            break;
        case 'Closed':
        case 'Selesai':
        case 'Archived':
            $badge_class = 'info';
            break;
        case 'Revisi':
            $badge_class = 'warning';
            break;
        case 'Rejected':
        case 'Ditolak':
            $badge_class = 'danger';
            break;
        case 'Draft':
            $badge_class = 'secondary';
            break;
        default:
            // Sedang di tahap approval
            $badge_class = 'primary';
            break;
    }
    return "<span class=\"badge badge-{$badge_class} badge-status\">{$label}</span>";
}

// Label Bulan
$daftar_bulan = [
    '01' => 'Januari', '02' => 'Februari', '03' => 'Maret', '04' => 'April',
    '05' => 'Mei', '06' => 'Juni', '07' => 'Juli', '08' => 'Agustus',
    '09' => 'September', '10' => 'Oktober', '11' => 'November', '12' => 'Desember'
];

// Ambil parameter filter
$filter_bulan  = isset($_GET['bulan']) ? trim($_GET['bulan']) : date('m');
$filter_tahun  = isset($_GET['tahun']) ? trim($_GET['tahun']) : date('Y');
$filter_cabang = isset($_GET['cabang']) ? trim($_GET['cabang']) : '';
$filter_tipe   = isset($_GET['tipe_anggaran']) ? trim($_GET['tipe_anggaran']) : '';
$filter_status = isset($_GET['status']) ? trim($_GET['status']) : 'approved'; // Default: Disetujui / Aktif

// Build WHERE Clause
$where_clauses = ["pmb.period_year = ?"];
$params = [intval($filter_tahun)];
$types = "i";

if ($filter_bulan !== '' && $filter_bulan !== 'all') {
    $where_clauses[] = "pmb.period_month = ?";
    $params[] = intval($filter_bulan);
    $types .= "i";
}

// Filter Cabang
if (!empty($filter_cabang)) {
    $where_clauses[] = "u.id_cabang = (SELECT id_cabang FROM master_cabang WHERE nama_cabang = ? LIMIT 1)";
    $params[] = $filter_cabang;
    $types .= "s";
}

// Filter Tipe Anggaran (Anggaran Biasa / Anggaran Besar / Tipe spesifik)
if ($filter_tipe === 'Anggaran Biasa') {
    $where_clauses[] = "(pmb.budget_type = 'biasa' OR pmb.budget_type IS NULL)";
} elseif ($filter_tipe === 'Anggaran Besar') {
    $where_clauses[] = "pmb.budget_type = 'besar'";
} elseif (!empty($filter_tipe)) {
    $where_clauses[] = "pmb.tipe_anggaran = ?";
    $params[] = $filter_tipe;
    $types .= "s";
}

// Filter Status
if ($filter_status === 'approved') {
    // Anggaran yang sudah disetujui / aktif siap realisasi atau telah selesai
    $where_clauses[] = "pmb.status IN ('Active', 'Aktif', 'Closed', 'Selesai', 'Archived', 'Finance (Realisasi)')";
} elseif ($filter_status === 'pending') {
    // Menunggu tahap approval
    $where_clauses[] = "pmb.status IN ('Draft', 'Pending', 'Kacab', 'Asmen', 'Asmen Finance', 'Manager', 'Manager Finance', 'Manager Operasional', 'Finance', 'Direktur')";
} elseif ($filter_status !== 'all' && !empty($filter_status)) {
    $where_clauses[] = "pmb.status = ?";
    $params[] = $filter_status;
    $types .= "s";
}

$where_sql = implode(" AND ", $where_clauses);

$query = "SELECT 
    pmb.id_budget,
    pmb.id_budget AS no_ppx,
    pmb.budget_name,
    pmb.created_at AS tanggal_pengajuan,
    pmb.tipe_anggaran,
    u.nama_user AS nama_pic,
    d.nama_divisi,
    c.nama_cabang AS cabang,
    pmb.status,
    pmb.budget_type,
    pmb.total_allocation,
    pmb.approved_allocation,
    pmb.master_id,
    pmb.master_allocation,
    pmb.master_allocated,
    CASE
        WHEN pmb.master_id IS NOT NULL AND pmb.master_id <> '' AND pmb.master_allocation > 0 THEN pmb.master_allocation
        ELSE COALESCE(NULLIF(pmb.approved_allocation, 0), pmb.total_allocation)
    END AS effective_allocation,
    COALESCE(pmb.total_used, 0) AS total_used,
    (CASE
        WHEN pmb.master_id IS NOT NULL AND pmb.master_id <> '' AND pmb.master_allocation > 0 THEN pmb.master_allocation
        ELSE COALESCE(NULLIF(pmb.approved_allocation, 0), pmb.total_allocation)
    END - COALESCE(pmb.total_used, 0)) AS total_remaining,
    pmb.file_excel
FROM ppx_monthly_budget pmb
LEFT JOIN user_dfm u ON pmb.created_by = u.id_user
LEFT JOIN divisi d ON u.divisi = d.id_divisi
LEFT JOIN master_cabang c ON u.id_cabang = c.id_cabang
WHERE $where_sql
ORDER BY pmb.created_at DESC, pmb.id_budget DESC";

$stmt = mysqli_prepare($conn, $query);
if (!$stmt) {
    die("Query Error: " . mysqli_error($conn));
}

mysqli_stmt_bind_param($stmt, $types, ...$params);
mysqli_stmt_execute($stmt);
$result = mysqli_stmt_get_result($stmt);

// Ambil data cabang untuk dropdown filter
$cabang_query = "SELECT nama_cabang FROM master_cabang ORDER BY nama_cabang ASC";
$cabang_result = mysqli_query($conn, $cabang_query);

// Data Tahun untuk Dropdown Filter
$tahun_query = "SELECT DISTINCT period_year as tahun FROM ppx_monthly_budget ORDER BY tahun DESC";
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
    <title>Report PPX Semua Cabang - DF GROUP</title>
    <link rel="icon" href="../assets/img/dua.png" type="image/png">

    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <link rel="stylesheet" href="../assets/plugins/datatables/datatables.min.css">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" />
    <style>
        .badge-status {
            font-size: 0.8rem;
            padding: 5px 10px;
        }
        .badge-anggaran-besar {
            background-color: #6f42c1;
            color: #fff;
        }
    </style>
</head>

<body>
    <div class="main-wrapper">
        <?php
    $layout_dir = realpath(__DIR__ . '/../layouts');
    if ($layout_dir && file_exists($layout_dir . '/navbar.php')) {
        include $layout_dir . '/navbar.php';
    }
        ?>

        <div class="page-wrapper">
            <div class="content container-fluid">
                <!-- Page Header -->
                <div class="page-header">
                    <div class="row align-items-center">
                        <div class="col">
                            <h3 class="page-title">Report PPX Semua Cabang (Anggaran Bulanan)</h3>
                            <ul class="breadcrumb">
                                <li class="breadcrumb-item"><a href="../index.php">Dashboard</a></li>
                                <li class="breadcrumb-item active">Laporan Anggaran Bulanan</li>
                            </ul>
                        </div>
                        <div class="col-auto">
                            <button type="button" class="btn btn-success btn-sm font-weight-bold" id="btnExportPick">
                                <i class="fas fa-file-excel mr-1"></i> Export Excel
                            </button>
                        </div>
                    </div>
                </div>

                <!-- Filter Card -->
                <div class="row">
                    <div class="col-md-12">
                        <div class="card">
                            <div class="card-header">
                                <h5 class="card-title mb-0"><i class="fas fa-filter mr-1"></i> Filter Laporan Anggaran</h5>
                            </div>
                            <div class="card-body">
                                <form method="GET" action="dashboard.php">
                                    <div class="row align-items-end">
                                        <div class="col-md-2">
                                            <div class="form-group mb-0">
                                                <label>Bulan</label>
                                                <select class="form-control select2" name="bulan" required>
                                                    <option value="all" <?= ($filter_bulan === 'all') ? 'selected' : '' ?>>-- Semua Bulan --</option>
                                                    <?php foreach ($daftar_bulan as $num => $name): ?>
                                                        <option value="<?= $num ?>" <?= ($filter_bulan !== 'all' && str_pad($filter_bulan, 2, '0', STR_PAD_LEFT) === $num) ? 'selected' : '' ?>>
                                                            <?= $name ?>
                                                        </option>
                                                    <?php endforeach; ?>
                                                </select>
                                            </div>
                                        </div>
                                        <div class="col-md-2">
                                            <div class="form-group mb-0">
                                                <label>Tahun</label>
                                                <select class="form-control select2" name="tahun" required>
                                                    <?php foreach ($list_tahun as $thn): ?>
                                                        <option value="<?= $thn ?>" <?= ($filter_tahun == $thn) ? 'selected' : '' ?>>
                                                            <?= $thn ?>
                                                        </option>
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
                                                        <option value="<?= htmlspecialchars($c['nama_cabang']) ?>" <?= ($filter_cabang === $c['nama_cabang']) ? 'selected' : '' ?>>
                                                            <?= htmlspecialchars($c['nama_cabang']) ?>
                                                        </option>
                                                    <?php endwhile; ?>
                                                </select>
                                            </div>
                                        </div>
                                        <div class="col-md-2">
                                            <div class="form-group mb-0">
                                                <label>Tipe Anggaran</label>
                                                <select class="form-control select2" name="tipe_anggaran">
                                                    <option value="">-- Semua Tipe --</option>
                                                    <option value="Anggaran Biasa" <?= ($filter_tipe === 'Anggaran Biasa') ? 'selected' : '' ?>>Anggaran Biasa</option>
                                                    <option value="Anggaran Besar" <?= ($filter_tipe === 'Anggaran Besar') ? 'selected' : '' ?>>Anggaran Besar</option>
                                                </select>
                                            </div>
                                        </div>
                                        <div class="col-md-2">
                                            <div class="form-group mb-0">
                                                <label>Status</label>
                                                <select class="form-control select2" name="status">
                                                    <option value="approved" <?= ($filter_status === 'approved') ? 'selected' : '' ?>>Disetujui / Aktif (Default)</option>
                                                    <option value="all" <?= ($filter_status === 'all') ? 'selected' : '' ?>>-- Semua Status --</option>
                                                    <option value="pending" <?= ($filter_status === 'pending') ? 'selected' : '' ?>>Menunggu Approval</option>
                                                    <option value="Asmen Finance" <?= ($filter_status === 'Asmen Finance') ? 'selected' : '' ?>>Asmen Finance</option>
                                                    <option value="Kacab" <?= ($filter_status === 'Kacab') ? 'selected' : '' ?>>Kacab</option>
                                                    <option value="Manager Finance" <?= ($filter_status === 'Manager Finance') ? 'selected' : '' ?>>Manager Finance</option>
                                                    <option value="Manager Operasional" <?= ($filter_status === 'Manager Operasional') ? 'selected' : '' ?>>Manajer Ops</option>
                                                    <option value="Finance (Realisasi)" <?= ($filter_status === 'Finance (Realisasi)') ? 'selected' : '' ?>>Realisasi Finance</option>
                                                    <option value="Active" <?= ($filter_status === 'Active') ? 'selected' : '' ?>>Aktif</option>
                                                    <option value="Closed" <?= ($filter_status === 'Closed') ? 'selected' : '' ?>>Selesai / Tutup Buku</option>
                                                    <option value="Revisi" <?= ($filter_status === 'Revisi') ? 'selected' : '' ?>>Revisi</option>
                                                    <option value="Rejected" <?= ($filter_status === 'Rejected') ? 'selected' : '' ?>>Ditolak</option>
                                                </select>
                                            </div>
                                        </div>
                                        <div class="col-md-2">
                                            <button type="submit" class="btn btn-primary btn-block"><i class="fas fa-search mr-1"></i> Tampilkan</button>
                                            <a href="dashboard.php" class="btn btn-secondary btn-block mt-2"><i class="fas fa-sync mr-1"></i> Reset</a>
                                        </div>
                                    </div>
                                    <div class="row mt-2">
                                        <div class="col-12 text-muted">
                                            <small><i class="fas fa-info-circle mr-1"></i> Filter default menampilkan anggaran yang telah disetujui / aktif. Gunakan pilihan Status untuk melihat data draft, pending, atau riwayat lainnya.</small>
                                        </div>
                                    </div>
                                </form>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Form Pick untuk Export Excel -->
                <form id="exportForm" action="export_excel.php" method="POST" target="_blank">
                    <!-- HIDDEN FILTERS -->
                    <input type="hidden" name="bulan" value="<?= htmlspecialchars($filter_bulan) ?>">
                    <input type="hidden" name="tahun" value="<?= htmlspecialchars($filter_tahun) ?>">
                    <input type="hidden" name="cabang" value="<?= htmlspecialchars($filter_cabang) ?>">
                    <input type="hidden" name="tipe_anggaran" value="<?= htmlspecialchars($filter_tipe) ?>">
                    <input type="hidden" name="status" value="<?= htmlspecialchars($filter_status) ?>">

                    <!-- Table Card -->
                    <div class="row mt-3">
                        <div class="col-sm-12">
                            <div class="card table-card">
                                <div class="card-body">
                                    <div class="table-responsive">
                                        <table class="table table-striped table-hover" id="reportTable" style="width:100%">
                                            <thead class="thead-light">
                                                <tr>
                                                    <th class="text-center" style="width: 40px;">
                                                        <input type="checkbox" id="selectAllPicks"> All
                                                    </th>
                                                    <th style="width: 40px;">No</th>
                                                    <th>Tanggal</th>
                                                    <th>Cabang</th>
                                                    <th>Tipe</th>
                                                    <th>Nama Budget</th>
                                                    <th>PIC</th>
                                                    <th>Divisi</th>
                                                    <th class="text-right">Alokasi (Rp)</th>
                                                    <th class="text-right">Terpakai (Rp)</th>
                                                    <th class="text-right">Sisa (Rp)</th>
                                                    <th class="text-center">Lampiran</th>
                                                    <th>Status</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                            <?php 
                                            $no = 1;
                                            while ($row = mysqli_fetch_assoc($result)): 
                                                $isBesar = ($row['budget_type'] ?? '') === 'besar' || ($row['tipe_anggaran'] ?? '') === 'Anggaran Besar';
                                                $badgeTipe = $isBesar ? 'badge-anggaran-besar' : 'badge-info';
                                            ?>
                                                <tr>
                                                    <td class="text-center">
                                                        <input type="checkbox" name="picked_ppx[]" value="<?= htmlspecialchars($row['id_budget']) ?>" class="pick-checkbox">
                                                    </td>
                                                    <td><?= $no++ ?></td>
                                                    <td><?= date('d/m/Y', strtotime($row['tanggal_pengajuan'])) ?></td>
                                                    <td><strong><?= htmlspecialchars($row['cabang'] ?? '-') ?></strong></td>
                                                    <td><span class="badge <?= $badgeTipe ?>"><?= htmlspecialchars($row['tipe_anggaran'] ?? '-') ?></span></td>
                                                    <td><?= htmlspecialchars($row['budget_name'] ?? 'Paket Anggaran #' . $row['id_budget']) ?></td>
                                                    <td><?= htmlspecialchars($row['nama_pic'] ?? '-') ?></td>
                                                    <td><?= htmlspecialchars($row['nama_divisi'] ?? '-') ?></td>
                                                    <?php
                                                        $is_bertahap_rep = !empty($row['master_id']) && (float)($row['master_allocation'] ?? 0) > 0
                                                            && ((int)($row['master_allocated'] ?? 0) === 0 || (float)$row['master_allocation'] < ((float)$row['total_allocation'] - 0.01));
                                                    ?>
                                                    <td class="text-right font-weight-bold">
                                                        Rp <?= number_format($row['effective_allocation'], 0, ',', '.') ?>
                                                        <?php if ($is_bertahap_rep): ?>
                                                            <small class="d-block text-warning font-weight-normal">Bertahap / Anggaran Rp <?= number_format($row['total_allocation'], 0, ',', '.') ?></small>
                                                        <?php endif; ?>
                                                    </td>
                                                    <td class="text-right text-danger">Rp <?= number_format($row['total_used'], 0, ',', '.') ?></td>
                                                    <td class="text-right <?= $row['total_remaining'] < 0 ? 'text-danger' : 'text-success' ?> font-weight-bold">Rp <?= number_format($row['total_remaining'], 0, ',', '.') ?></td>
                                                    <td class="text-center">
                                                        <?php if (!empty($row['file_excel'])): ?>
                                                            <a href="../uploads/ppx_excel/<?= htmlspecialchars($row['file_excel']) ?>" class="btn btn-outline-success btn-sm" download title="Download Lampiran Excel">
                                                                <i class="fas fa-file-excel"></i>
                                                            </a>
                                                        <?php else: ?>
                                                            <span class="text-muted"><small>-</small></span>
                                                        <?php endif; ?>
                                                    </td>
                                                    <td><?= getBudgetStatusBadge($row['status'], $status_labels) ?></td>
                                                </tr>
                                            <?php endwhile; ?>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                </form>

                <?php
                if ($layout_dir && file_exists($layout_dir . '/footer.php')) {
                    include $layout_dir . '/footer.php';
                }
                ?>
            </div>
        </div>
    </div>

    <!-- Additional JS for DataTables and Select2 -->
    <script src="../assets/plugins/datatables/datatables.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>

    <script>
        $(document).ready(function() {
            $('.select2').select2({
                placeholder: "-- Pilih --",
                allowClear: true
            });

            $('#reportTable').DataTable({
                "pageLength": 25,
                "columnDefs": [
                    { "orderable": false, "targets": 0 }
                ],
                "language": {
                    "search": "Cari Cepat:",
                    "lengthMenu": "Tampilkan _MENU_ data",
                    "info": "Menampilkan _START_ sampai _END_ dari _TOTAL_ data",
                    "infoEmpty": "Menampilkan 0 sampai 0 dari 0 data",
                    "infoFiltered": "(difilter dari _MAX_ total data)",
                    "emptyTable": "Tidak ada data anggaran pada periode / filter ini",
                    "paginate": {
                        "first": "Awal",
                        "last": "Akhir",
                        "next": "&raquo;",
                        "previous": "&laquo;"
                    }
                }
            });

            // Feature Pick: Select All Checkboxes
            $('#selectAllPicks').on('click', function(){
                var isChecked = $(this).prop('checked');
                $('.pick-checkbox').prop('checked', isChecked);
            });

            // Handle Export Logic
            $('#btnExportPick').on('click', function(e){
                e.preventDefault();
                var checkedCount = $('.pick-checkbox:checked').length;
                if (checkedCount === 0) {
                    if (typeof showConfirm === 'function') {
                        showConfirm("Anda belum memilih (Pick) satupun data. Ingin mengekspor SEMUA data pada filter ini?", function() {
                            $('#exportForm').submit();
                        }, 'confirm');
                    } else {
                        if (confirm("Anda belum memilih (Pick) satupun data. Ingin mengekspor SEMUA data pada filter ini?")) {
                            $('#exportForm').submit();
                        }
                    }
                } else {
                    $('#exportForm').submit();
                }
            });
        });
    </script>
</body>

</html>
