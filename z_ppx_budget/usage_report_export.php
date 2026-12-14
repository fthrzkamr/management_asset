<?php
require_once __DIR__ . '/../dist/config/config.php';
require_once __DIR__ . '/../dist/config/auth_helper.php';

$auth = new AuthHelper($conn);
if (!$auth->isLoggedIn() || !$auth->hasPermission('report_ppx', 'read')) {
    die("Akses ditolak.");
}

$filter_year   = isset($_GET['year']) ? intval($_GET['year']) : intval(date('Y'));
$filter_month  = isset($_GET['month']) ? intval($_GET['month']) : intval(date('n'));
$filter_master = isset($_GET['master_id']) ? trim($_GET['master_id']) : '';
$filter_status = isset($_GET['status']) ? trim($_GET['status']) : '';

$user_id = (int)$_SESSION['id_user'];
$u_res = mysqli_query($conn, "SELECT u.id_cabang FROM user_dfm u WHERE u.id_user = $user_id");
$u_row = $u_res ? mysqli_fetch_assoc($u_res) : [];
$user_cabang_id = (int)($u_row['id_cabang'] ?? 0);

$where_conditions = [];
if ($filter_year > 0)  $where_conditions[] = "mb.period_year = $filter_year";
if ($filter_month > 0) $where_conditions[] = "mb.period_month = $filter_month";
$vis_cond = $auth->getMonthlyBudgetVisibilityCondition('mb', 'u', 'creator_div_name', $user_cabang_id);
if ($vis_cond !== '') $where_conditions[] = $vis_cond;
if ($filter_master !== '') $where_conditions[] = "mb.master_id = '" . mysqli_real_escape_string($conn, $filter_master) . "'";
if ($filter_status !== '') $where_conditions[] = "mb.status = '" . mysqli_real_escape_string($conn, $filter_status) . "'";

$where_clause = !empty($where_conditions) ? "WHERE " . implode(" AND ", $where_conditions) : "";

$query = "SELECT 
    mb.id_budget, mb.master_id, mb.period_year, mb.period_month, mb.budget_name, mb.status,
    u.nama_user as creator_name, mc.nama_cabang as cabang,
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
$where_clause
ORDER BY mb.period_year DESC, mb.period_month DESC, mb.id_budget DESC";

$res = mysqli_query($conn, $query);
$rows = [];
if ($res) while ($r = mysqli_fetch_assoc($res)) $rows[] = $r;

$month_names = ['Semua Bulan', 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni',
                'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];

$filename = 'Laporan_Pemakaian_Budget_' . date('Ymd_His') . '.xls';
header('Content-Type: application/vnd.ms-excel; charset=UTF-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Pragma: no-cache');
header('Expires: 0');
echo "\xEF\xBB\xBF";
?>
<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <style>
        table { border-collapse: collapse; width: 100%; font-family: Arial, sans-serif; font-size: 11px; }
        th, td { border: 1px solid #000; padding: 6px; }
        th { background-color: #1F4E78; color: #fff; text-align: center; }
        .text-right { text-align: right; }
        .text-center { text-align: center; }
        .total-row { background-color: #FFF2CC; font-weight: bold; }
    </style>
</head>
<body>
    <h3>LAPORAN PENGGUNAAN ANGGARAN BULANAN</h3>
    <p>Periode: <?= $month_names[$filter_month] ?> <?= $filter_year > 0 ? $filter_year : 'Semua Tahun' ?> | Status: <?= $filter_status !== '' ? htmlspecialchars($filter_status) : 'Semua' ?></p>
    <table>
        <thead>
            <tr>
                <th>No</th><th>Periode</th><th>Master ID</th><th>Nama Budget</th>
                <th>Alokasi (Rp)</th><th>Terpakai (Rp)</th><th>Sisa (Rp)</th><th>% Terpakai</th>
                <th>PIC</th><th>Cabang</th><th>Status</th>
            </tr>
        </thead>
        <tbody>
            <?php
            $no = 1; $s_alok = 0; $s_used = 0; $s_rem = 0;
            foreach ($rows as $r):
                $s_alok += (float)$r['sum_allocation'];
                $s_used += (float)$r['sum_used'];
                $s_rem  += (float)$r['sum_remaining'];
                $pct = $r['sum_allocation'] > 0 ? ($r['sum_used'] / $r['sum_allocation']) * 100 : 0;
            ?>
            <tr>
                <td class="text-center"><?= $no++ ?></td>
                <td class="text-center"><?= $month_names[(int)$r['period_month']] ?> <?= (int)$r['period_year'] ?></td>
                <td><?= htmlspecialchars($r['master_id'] ?: '-') ?></td>
                <td><?= htmlspecialchars($r['budget_name'] ?: '-') ?></td>
                <td class="text-right"><?= number_format((float)$r['sum_allocation'], 0, '', '') ?></td>
                <td class="text-right"><?= number_format((float)$r['sum_used'], 0, '', '') ?></td>
                <td class="text-right"><?= number_format((float)$r['sum_remaining'], 0, '', '') ?></td>
                <td class="text-center"><?= number_format($pct, 1) ?>%</td>
                <td><?= htmlspecialchars($r['creator_name'] ?: '-') ?></td>
                <td><?= htmlspecialchars($r['cabang'] ?: '-') ?></td>
                <td class="text-center"><?= htmlspecialchars($r['status']) ?></td>
            </tr>
            <?php endforeach; ?>
            <?php if (empty($rows)): ?>
            <tr><td colspan="11" class="text-center">Tidak ada data pada filter ini</td></tr>
            <?php endif; ?>
            <tr class="total-row">
                <td colspan="4" class="text-right">TOTAL</td>
                <td class="text-right"><?= number_format($s_alok, 0, '', '') ?></td>
                <td class="text-right"><?= number_format($s_used, 0, '', '') ?></td>
                <td class="text-right"><?= number_format($s_rem, 0, '', '') ?></td>
                <td colspan="4"></td>
            </tr>
        </tbody>
    </table>
</body>
</html>
<?php exit; ?>
