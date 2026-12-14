<?php
/**
 * Ambil ringkasan pengajuan anggaran bulanan cabang yang sudah disetujui Asmen / Manager
 * untuk periode bulan & tahun tertentu agar Master Budget bisa langsung copy total (clop).
 */
require_once __DIR__ . '/../dist/config/config.php';
require_once __DIR__ . '/../dist/config/auth_helper.php';

header('Content-Type: application/json; charset=utf-8');

$auth = new AuthHelper($conn);
if (!$auth->isLoggedIn() || !$auth->hasPermission('master_budget', 'read')) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Akses ditolak.']);
    exit();
}

$bulan = isset($_GET['bulan']) ? max(1, min(12, (int)$_GET['bulan'])) : (int)date('n');
$tahun = isset($_GET['tahun']) ? max(2000, min(2100, (int)$_GET['tahun'])) : (int)date('Y');

// Pengajuan yang sudah melewati approval Asmen / Manager (siap / aktif untuk bulan berjalan)
$sql = "
    SELECT pb.id_budget,
           pb.budget_name,
           pb.budget_type,
           pb.tipe_anggaran,
           pb.status,
           pb.master_id,
           COALESCE(NULLIF(pb.approved_allocation, 0), pb.total_allocation) AS nominal_approved,
           u.nama_user AS pic,
           COALESCE(mc.nama_cabang, 'Pusat / Umum') AS nama_cabang
    FROM ppx_monthly_budget pb
    LEFT JOIN user_dfm u ON pb.created_by = u.id_user
    LEFT JOIN master_cabang mc ON u.id_cabang = mc.id_cabang
    WHERE pb.period_month = ?
      AND pb.period_year = ?
      AND pb.status IN ('Finance (Realisasi)', 'Active', 'Pending')
    ORDER BY mc.nama_cabang ASC, pb.id_budget ASC
";

$stmt = mysqli_prepare($conn, $sql);
mysqli_stmt_bind_param($stmt, 'ii', $bulan, $tahun);
mysqli_stmt_execute($stmt);
$res = mysqli_stmt_get_result($stmt);

$items = [];
$total_all = 0.0;
$total_unlinked = 0.0;
$unlinked_ids = [];
$all_ids = [];

while ($row = mysqli_fetch_assoc($res)) {
    $nom = (float)$row['nominal_approved'];
    $has_master = !empty(trim((string)$row['master_id']));
    $items[] = [
        'id_budget'   => (int)$row['id_budget'],
        'cabang'      => $row['nama_cabang'],
        'budget_name' => $row['budget_name'],
        'pic'         => $row['pic'] ?: '-',
        'budget_type' => $row['budget_type'] ?: 'biasa',
        'status'      => $row['status'],
        'master_id'   => $row['master_id'] ?: '',
        'nominal'     => $nom,
        'has_master'  => $has_master,
    ];
    $total_all += $nom;
    $all_ids[] = (int)$row['id_budget'];
    if (!$has_master) {
        $total_unlinked += $nom;
        $unlinked_ids[] = (int)$row['id_budget'];
    }
}
mysqli_stmt_close($stmt);

// Hitung juga pengajuan periode yang masih menunggu approval Asmen / Manager
$stmt_p = mysqli_prepare($conn, "
    SELECT COUNT(*) AS cnt
    FROM ppx_monthly_budget
    WHERE period_month = ?
      AND period_year = ?
      AND status IN ('Kacab', 'Manager Operasional', 'Asmen Finance', 'Manager Finance')
");
mysqli_stmt_bind_param($stmt_p, 'ii', $bulan, $tahun);
mysqli_stmt_execute($stmt_p);
$res_p = mysqli_stmt_get_result($stmt_p);
$pending_count = $res_p ? (int)(mysqli_fetch_assoc($res_p)['cnt'] ?? 0) : 0;
mysqli_stmt_close($stmt_p);

echo json_encode([
    'success'        => true,
    'bulan'          => $bulan,
    'tahun'          => $tahun,
    'items'          => $items,
    'count'          => count($items),
    'total_all'      => $total_all,
    'total_unlinked' => $total_unlinked,
    'all_ids'        => $all_ids,
    'unlinked_ids'   => $unlinked_ids,
    'pending_count'  => $pending_count,
]);
