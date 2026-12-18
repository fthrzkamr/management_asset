<?php
// filepath: c:\xampp\htdocs\asset_dfm\z_ppx_budget\usage_report.php
require_once __DIR__ . '/../dist/config/config.php';
require_once __DIR__ . '/../dist/config/auth_helper.php';

$auth = new AuthHelper($conn);
if (!$auth->isLoggedIn()) {
    header("Location: ../login.php");
    exit();
}

// Cek permission - Laporan Anggaran Bulanan (report_ppx:read)
if (!$auth->hasPermission('report_ppx', 'read')) {
    $_SESSION['error'] = 'Anda tidak memiliki akses untuk halaman ini!';
    header("Location: ../index.php");
    exit();
}

// Get filter parameters
$filter_year   = isset($_GET['year']) ? intval($_GET['year']) : intval(date('Y'));
$filter_month  = isset($_GET['month']) ? intval($_GET['month']) : intval(date('n')); // 0 = Semua Bulan
$filter_master = isset($_GET['master_id']) ? trim($_GET['master_id']) : '';
$filter_status = isset($_GET['status']) ? trim($_GET['status']) : '';

// Get current user's division & cabang
$user_id = (int)$_SESSION['id_user'];
$user_query = "SELECT d.nama_divisi, u.id_cabang 
               FROM user_dfm u 
               LEFT JOIN divisi d ON u.divisi = d.id_divisi 
               WHERE u.id_user = $user_id";
$user_result = mysqli_query($conn, $user_query);
$user_data = $user_result ? mysqli_fetch_assoc($user_result) : [];
$user_division = $user_data['nama_divisi'] ?? '';
$user_cabang_id = $user_data['id_cabang'] ?? '';

// Build WHERE clause
$where_conditions = [];
if ($filter_year > 0) {
    $where_conditions[] = "mb.period_year = $filter_year";
}
if ($filter_month > 0) {
    $where_conditions[] = "mb.period_month = $filter_month";
}

// Filter berdasarkan permission visibilitas anggaran
$vis_cond = $auth->getMonthlyBudgetVisibilityCondition('mb', 'u', 'creator_div_name', (int)$user_cabang_id);
if ($vis_cond !== '') {
    $where_conditions[] = $vis_cond;
}

if (!empty($filter_master)) {
    $where_conditions[] = "mb.master_id = '" . mysqli_real_escape_string($conn, $filter_master) . "'";
}

if (!empty($filter_status)) {
    $where_conditions[] = "mb.status = '" . mysqli_real_escape_string($conn, $filter_status) . "'";
}

$where_clause = !empty($where_conditions) ? "WHERE " . implode(" AND ", $where_conditions) : "";

$query = "SELECT 
    mb.id_budget,
    mb.master_id,
    mb.period_year,
    mb.period_month,
    mb.budget_name,
    mb.total_allocation,
    mb.approved_allocation,
    mb.master_allocation,
    mb.master_allocated,
    mb.total_used,
    mb.total_remaining,
    mb.status,
    mb.created_at,
    u.nama_user as creator_name,
    mc.nama_cabang as cabang,
    COUNT(mbi.id_budget_item) as total_items,
    CASE
        WHEN mb.master_id IS NOT NULL AND mb.master_id <> '' AND mb.master_allocation > 0 THEN mb.master_allocation
        ELSE COALESCE(NULLIF(mb.approved_allocation, 0), mb.total_allocation)
    END as sum_allocation,
    COALESCE(mb.total_used, 0) as sum_used,
    (CASE
        WHEN mb.master_id IS NOT NULL AND mb.master_id <> '' AND mb.master_allocation > 0 THEN mb.master_allocation
        ELSE COALESCE(NULLIF(mb.approved_allocation, 0), mb.total_allocation)
    END - COALESCE(mb.total_used, 0)) as sum_remaining
FROM ppx_monthly_budget mb
LEFT JOIN user_dfm u ON mb.created_by = u.id_user
LEFT JOIN divisi creator_div_name ON u.divisi = creator_div_name.id_divisi
LEFT JOIN master_cabang mc ON u.id_cabang = mc.id_cabang
LEFT JOIN ppx_monthly_budget_item mbi ON mb.id_budget = mbi.id_budget
$where_clause
GROUP BY mb.id_budget, mb.master_id, mb.period_year, mb.period_month, mb.budget_name, 
         mb.total_allocation, mb.approved_allocation, mb.master_allocation, mb.master_allocated,
         mb.total_used, mb.total_remaining, mb.status, mb.created_at, u.nama_user, mc.nama_cabang
ORDER BY mb.period_year DESC, mb.period_month DESC, mb.created_at DESC";

$result = mysqli_query($conn, $query);
if (!$result) {
    die("Query Error: " . mysqli_error($conn));
}

$total_allocation = 0.0;
$total_used = 0.0;
$total_remaining = 0.0;
$budgets = [];

while ($row = mysqli_fetch_assoc($result)) {
    $budgets[] = $row;
    // Hitung summary sesuai filter yang tampil (kecualikan Rejected/Ditolak bila filter status = Semua)
    if (!empty($filter_status) || !in_array($row['status'], ['Rejected', 'Ditolak'], true)) {
        $total_allocation += floatval($row['sum_allocation']);
        $total_used += floatval($row['sum_used']);
        $total_remaining += floatval($row['sum_remaining']);
    }
}

$usage_percentage = $total_allocation > 0 ? ($total_used / $total_allocation) * 100 : 0;

// Available master budgets (non-null)
$master_query = "SELECT DISTINCT master_id FROM ppx_monthly_budget WHERE master_id IS NOT NULL AND master_id <> '' ORDER BY master_id";
$master_result = mysqli_query($conn, $master_query);
$master_ids = [];
if ($master_result) {
    while ($row = mysqli_fetch_assoc($master_result)) {
        $master_ids[] = $row['master_id'];
    }
}

// Available years (include DB years + current year + next year)
$year_set = [(int)date('Y'), (int)date('Y') + 1];
$yq = mysqli_query($conn, "SELECT DISTINCT period_year FROM ppx_monthly_budget WHERE period_year IS NOT NULL");
if ($yq) {
    while ($yr = mysqli_fetch_assoc($yq)) {
        $year_set[] = (int)$yr['period_year'];
    }
}
for ($y = (int)date('Y'); $y >= 2024; $y--) {
    $year_set[] = $y;
}
$year_options = array_values(array_unique($year_set));
rsort($year_options);

$month_names = ['Semua Bulan', 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni',
                'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];

$status_options = [
    'Finance (Realisasi)', 'Active', 'Pending', 'Draft', 'Kacab',
    'Asmen Finance', 'Manager Finance', 'Manager Operasional', 'Revisi', 'Rejected', 'Closed'
];

$success_message = $_SESSION['success'] ?? '';
$error_message = $_SESSION['error'] ?? '';
unset($_SESSION['success'], $_SESSION['error']);
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Laporan Penggunaan Anggaran</title>
    <link rel="icon" href="../assets/img/dua.png" type="image/png">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <link rel="stylesheet" href="../assets/plugins/datatables/datatables.min.css">
    <style>
        .summary-card { border-left: 4px solid; transition: transform 0.2s; }
        .summary-card:hover { transform: translateY(-2px); box-shadow: 0 4px 8px rgba(0, 0, 0, 0.1); }
        .summary-card.allocation { border-left-color: #007bff; }
        .summary-card.used { border-left-color: #ffc107; }
        .summary-card.remaining { border-left-color: #28a745; }
        .summary-card.percentage { border-left-color: #17a2b8; }
        .filter-card { background-color: #f8f9fa; border: 1px solid #dee2e6; }
        .badge-usage { font-size: 0.85rem; padding: 0.35rem 0.65rem; }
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
                <div class="page-header">
                    <div class="row align-items-center">
                        <div class="col">
                            <h3 class="page-title">Laporan Penggunaan Anggaran</h3>
                            <ul class="breadcrumb">
                                <li class="breadcrumb-item"><a href="../index.php">Dashboard</a></li>
                                <li class="breadcrumb-item"><a href="dashboard.php">Anggaran Bulanan</a></li>
                                <li class="breadcrumb-item active">Laporan Penggunaan</li>
                            </ul>
                        </div>
                        <div class="col-auto">
                            <a href="usage_report_export.php?year=<?= (int)$filter_year ?>&month=<?= (int)$filter_month ?>&master_id=<?= urlencode($filter_master) ?>&status=<?= urlencode($filter_status) ?>"
                               class="btn btn-success btn-sm font-weight-bold" target="_blank">
                                <i class="fas fa-file-excel mr-1"></i> Export Excel
                            </a>
                        </div>
                    </div>
                </div>

                <?php if ($success_message): ?>
                    <div class="alert alert-success alert-dismissible fade show">
                        <i class="fas fa-check-circle"></i> <?= htmlspecialchars($success_message) ?>
                        <button type="button" class="close" data-dismiss="alert"><span>&times;</span></button>
                    </div>
                <?php endif; ?>
                <?php if ($error_message): ?>
                    <div class="alert alert-danger alert-dismissible fade show">
                        <i class="fas fa-exclamation-circle"></i> <?= htmlspecialchars($error_message) ?>
                        <button type="button" class="close" data-dismiss="alert"><span>&times;</span></button>
                    </div>
                <?php endif; ?>

                <!-- Filter Card -->
                <div class="row mb-3">
                    <div class="col-12">
                        <div class="card filter-card">
                            <div class="card-body">
                                <form method="GET" action="usage_report.php" class="form-row align-items-end">
                                    <div class="col-md-2 mb-2">
                                        <label class="small font-weight-bold">Tahun:</label>
                                        <select name="year" class="form-control form-control-sm">
                                            <option value="0" <?= $filter_year === 0 ? 'selected' : '' ?>>Semua Tahun</option>
                                            <?php foreach ($year_options as $y): ?>
                                                <option value="<?= $y ?>" <?= $filter_year === $y ? 'selected' : '' ?>><?= $y ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="col-md-2 mb-2">
                                        <label class="small font-weight-bold">Bulan:</label>
                                        <select name="month" class="form-control form-control-sm">
                                            <?php for ($idx = 0; $idx <= 12; $idx++): ?>
                                                <option value="<?= $idx ?>" <?= $filter_month === $idx ? 'selected' : '' ?>><?= $month_names[$idx] ?></option>
                                            <?php endfor; ?>
                                        </select>
                                    </div>
                                    <div class="col-md-3 mb-2">
                                        <label class="small font-weight-bold">Master Budget:</label>
                                        <select name="master_id" class="form-control form-control-sm">
                                            <option value="">Semua Master</option>
                                            <?php foreach ($master_ids as $mid): ?>
                                                <option value="<?= htmlspecialchars($mid) ?>" <?= $filter_master === $mid ? 'selected' : '' ?>>
                                                    <?= htmlspecialchars($mid) ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="col-md-3 mb-2">
                                        <label class="small font-weight-bold">Status:</label>
                                        <select name="status" class="form-control form-control-sm">
                                            <option value="">Semua Status</option>
                                            <?php foreach ($status_options as $st_opt): ?>
                                                <option value="<?= htmlspecialchars($st_opt) ?>" <?= $filter_status === $st_opt ? 'selected' : '' ?>>
                                                    <?= htmlspecialchars($st_opt) ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="col-md-2 mb-2 d-flex" style="gap: 6px;">
                                        <button type="submit" class="btn btn-primary btn-sm flex-fill">
                                            <i class="fas fa-filter"></i> Filter
                                        </button>
                                        <a href="usage_report.php" class="btn btn-secondary btn-sm" title="Reset">
                                            <i class="fas fa-redo"></i>
                                        </a>
                                    </div>
                                </form>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Summary Statistics -->
                <div class="row">
                    <div class="col-xl-3 col-md-6 mb-3">
                        <div class="card summary-card allocation">
                            <div class="card-body">
                                <div class="d-flex justify-content-between align-items-center">
                                    <div>
                                        <h6 class="text-muted mb-1">Total Alokasi</h6>
                                        <h4 class="mb-0 text-primary">Rp <?= number_format($total_allocation, 0, ',', '.') ?></h4>
                                    </div>
                                    <div class="text-primary"><i class="fas fa-wallet fa-2x"></i></div>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="col-xl-3 col-md-6 mb-3">
                        <div class="card summary-card used">
                            <div class="card-body">
                                <div class="d-flex justify-content-between align-items-center">
                                    <div>
                                        <h6 class="text-muted mb-1">Total Terpakai</h6>
                                        <h4 class="mb-0 text-warning">Rp <?= number_format($total_used, 0, ',', '.') ?></h4>
                                    </div>
                                    <div class="text-warning"><i class="fas fa-arrow-down fa-2x"></i></div>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="col-xl-3 col-md-6 mb-3">
                        <div class="card summary-card remaining">
                            <div class="card-body">
                                <div class="d-flex justify-content-between align-items-center">
                                    <div>
                                        <h6 class="text-muted mb-1">Total Sisa</h6>
                                        <h4 class="mb-0 text-success">Rp <?= number_format($total_remaining, 0, ',', '.') ?></h4>
                                    </div>
                                    <div class="text-success"><i class="fas fa-money-bill-wave fa-2x"></i></div>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="col-xl-3 col-md-6 mb-3">
                        <div class="card summary-card percentage">
                            <div class="card-body">
                                <div class="d-flex justify-content-between align-items-center">
                                    <div>
                                        <h6 class="text-muted mb-1">Persentase Terpakai</h6>
                                        <h4 class="mb-0 text-info"><?= number_format($usage_percentage, 2) ?>%</h4>
                                    </div>
                                    <div class="text-info"><i class="fas fa-chart-pie fa-2x"></i></div>
                                </div>
                                <div class="progress mt-2" style="height: 8px;">
                                    <?php $bar_color = $usage_percentage < 50 ? 'success' : ($usage_percentage < 80 ? 'warning' : 'danger'); ?>
                                    <div class="progress-bar bg-<?= $bar_color ?>" role="progressbar" style="width: <?= min(100, $usage_percentage) ?>%"></div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Usage Report Table -->
                <div class="row">
                    <div class="col-12">
                        <div class="card">
                            <div class="card-header">
                                <h5 class="card-title mb-0">
                                    <i class="fas fa-table"></i> Detail Penggunaan Anggaran (<?= count($budgets) ?> Budget)
                                </h5>
                            </div>
                            <div class="card-body">
                                <div class="table-responsive">
                                    <table id="usageTable" class="table table-striped table-hover table-sm" style="width:100%">
                                        <thead>
                                            <tr>
                                                <th width="3%">No.</th>
                                                <th width="10%">Periode</th>
                                                <th width="10%">Master ID</th>
                                                <th width="16%">Nama Budget</th>
                                                <th width="11%" class="text-right">Alokasi</th>
                                                <th width="11%" class="text-right">Terpakai</th>
                                                <th width="11%" class="text-right">Sisa</th>
                                                <th width="8%" class="text-center">% Terpakai</th>
                                                <th width="9%">PIC</th>
                                                <th width="8%">Cabang</th>
                                                <th width="8%">Status</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php $no = 1; foreach ($budgets as $budget):
                                                $budget_usage = $budget['sum_allocation'] > 0
                                                    ? ($budget['sum_used'] / $budget['sum_allocation']) * 100
                                                    : 0;
                                                $badge_class = $budget_usage < 50 ? 'success' : ($budget_usage < 80 ? 'warning' : 'danger');
                                                $is_bertahap_ur = !empty($budget['master_id']) && (float)($budget['master_allocation'] ?? 0) > 0
                                                    && ((int)($budget['master_allocated'] ?? 0) === 0 || (float)$budget['master_allocation'] < ((float)$budget['total_allocation'] - 0.01));
                                            ?>
                                            <tr>
                                                <td><?= $no++ ?></td>
                                                <td data-order="<?= sprintf('%04d-%02d', $budget['period_year'], $budget['period_month']) ?>">
                                                    <?= $month_names[(int)$budget['period_month']] ?> <?= (int)$budget['period_year'] ?>
                                                </td>
                                                <td><strong><?= htmlspecialchars($budget['master_id'] ?: '-') ?></strong></td>
                                                <td>
                                                    <a href="monthly_budget_detail.php?id=<?= (int)$budget['id_budget'] ?>" class="font-weight-bold">
                                                        <?= htmlspecialchars($budget['budget_name'] ?: ('Anggaran #' . $budget['id_budget'])) ?>
                                                    </a>
                                                </td>
                                                <td class="text-right">
                                                    Rp <?= number_format($budget['sum_allocation'], 0, ',', '.') ?>
                                                    <?php if ($is_bertahap_ur): ?>
                                                        <small class="d-block text-warning">Bertahap / Anggaran Rp <?= number_format($budget['total_allocation'], 0, ',', '.') ?></small>
                                                    <?php endif; ?>
                                                </td>
                                                <td class="text-right text-warning font-weight-bold">Rp <?= number_format($budget['sum_used'], 0, ',', '.') ?></td>
                                                <td class="text-right <?= $budget['sum_remaining'] < 0 ? 'text-danger' : 'text-success' ?> font-weight-bold">Rp <?= number_format($budget['sum_remaining'], 0, ',', '.') ?></td>
                                                <td class="text-center">
                                                    <span class="badge badge-<?= $badge_class ?> badge-usage">
                                                        <?= number_format($budget_usage, 1) ?>%
                                                    </span>
                                                </td>
                                                <td><?= htmlspecialchars($budget['creator_name'] ?? '-') ?></td>
                                                <td><?= htmlspecialchars($budget['cabang'] ?? '-') ?></td>
                                                <td>
                                                    <?php
                                                    $st = $budget['status'];
                                                    $st_cls = 'secondary';
                                                    if ($st === 'Active' || $st === 'Finance (Realisasi)') $st_cls = 'success';
                                                    elseif (in_array($st, ['Pending', 'Asmen Finance', 'Manager Finance', 'Kacab', 'Manager Operasional'], true)) $st_cls = 'warning';
                                                    elseif (in_array($st, ['Rejected', 'Revisi'], true)) $st_cls = 'danger';
                                                    ?>
                                                    <span class="badge badge-<?= $st_cls ?>"><?= htmlspecialchars($st) ?></span>
                                                </td>
                                            </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <?php
                if ($layout_dir && file_exists($layout_dir . '/footer.php')) {
                    include $layout_dir . '/footer.php';
                }
                ?>
    <script src="../assets/plugins/datatables/datatables.min.js"></script>
    <script>
        $(document).ready(function() {
            if ($.fn.DataTable) {
                $('#usageTable').DataTable({
                    "order": [[1, 'desc']],
                    "pageLength": 25,
                    "language": {
                        "search": "Cari:",
                        "lengthMenu": "Tampilkan _MENU_ data",
                        "info": "Menampilkan _START_ sampai _END_ dari _TOTAL_ data",
                        "infoEmpty": "Menampilkan 0 sampai 0 dari 0 data",
                        "zeroRecords": "Tidak ada data yang sesuai",
                        "emptyTable": "Tidak ada data dengan filter yang dipilih",
                        "paginate": { "first": "Pertama", "last": "Terakhir", "next": "&raquo;", "previous": "&laquo;" }
                    }
                });
            }
        });
    </script>
</body>
</html>
