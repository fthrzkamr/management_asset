<?php
require_once __DIR__ . '/../dist/config/config.php';
require_once __DIR__ . '/../dist/config/auth_helper.php';

$auth = new AuthHelper($conn);
if (!$auth->isLoggedIn() || !$auth->hasPermission('report_ppx', 'read')) {
    die("Akses ditolak.");
}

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

$res = mysqli_query($conn, "
    SELECT mb.*, u.nama_user AS creator_name,
           COUNT(pb.id_budget) AS jml_pengajuan,
           COALESCE(SUM(COALESCE(NULLIF(pb.approved_allocation, 0), pb.total_allocation)), 0) AS total_pengajuan_terhubung,
           COALESCE(SUM(pb.total_used), 0) AS total_realisasi_terpakai
    FROM master_budget mb
    LEFT JOIN user_dfm u ON mb.created_by = u.id_user
    LEFT JOIN ppx_monthly_budget pb ON pb.master_id = mb.master_id
    WHERE $where_sql
    GROUP BY mb.master_id
    ORDER BY mb.tanggal DESC, mb.created_at DESC
");
$rows = [];
if ($res) while ($r = mysqli_fetch_assoc($res)) $rows[] = $r;

$filename = 'Laporan_Master_Anggaran_' . date('Ymd_His') . '.xls';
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
    <h3>LAPORAN MASTER ANGGARAN - PT. DUA FARMA MAHAKARSA</h3>
    <p>Tahun: <?= $filter_tahun > 0 ? $filter_tahun : 'Semua Tahun' ?> | Bulan: <?= $filter_bulan === 'all' ? 'Semua Bulan' : ($daftar_bulan[(int)$filter_bulan] ?? '-') ?></p>
    <table>
        <thead>
            <tr>
                <th>No</th><th>Master ID</th><th>Periode</th><th>Tanggal</th><th>Kategori</th><th>Deskripsi</th>
                <th>Dana Master (Rp)</th><th>Jml Pengajuan</th><th>Total Pengajuan Terhubung (Rp)</th><th>Realisasi Terpakai (Rp)</th><th>Sisa Saldo (Rp)</th><th>Dibuat Oleh</th>
            </tr>
        </thead>
        <tbody>
            <?php
            $no = 1; $s_in = 0; $s_peng = 0; $s_real = 0; $s_bal = 0;
            foreach ($rows as $r):
                $s_in   += (float)$r['amount_in'];
                $s_peng += (float)$r['total_pengajuan_terhubung'];
                $s_real += (float)$r['total_realisasi_terpakai'];
                $s_bal  += (float)$r['balance'];
                $p_m = (int)($r['periode_bulan'] ?: date('n', strtotime($r['tanggal'])));
                $p_y = (int)($r['periode_tahun'] ?: date('Y', strtotime($r['tanggal'])));
            ?>
            <tr>
                <td class="text-center"><?= $no++ ?></td>
                <td><?= htmlspecialchars($r['master_id']) ?></td>
                <td class="text-center"><?= ($daftar_bulan[$p_m] ?? '-') . ' ' . $p_y ?></td>
                <td class="text-center"><?= date('d/m/Y', strtotime($r['tanggal'])) ?></td>
                <td><?= htmlspecialchars($r['kategori'] ?: '-') ?></td>
                <td><?= htmlspecialchars($r['description'] ?: '-') ?></td>
                <td class="text-right"><?= number_format((float)$r['amount_in'], 0, '', '') ?></td>
                <td class="text-center"><?= (int)$r['jml_pengajuan'] ?></td>
                <td class="text-right"><?= number_format((float)$r['total_pengajuan_terhubung'], 0, '', '') ?></td>
                <td class="text-right"><?= number_format((float)$r['total_realisasi_terpakai'], 0, '', '') ?></td>
                <td class="text-right"><?= number_format((float)$r['balance'], 0, '', '') ?></td>
                <td><?= htmlspecialchars($r['creator_name'] ?: ($r['created_by'] ?: '-')) ?></td>
            </tr>
            <?php endforeach; ?>
            <?php if (empty($rows)): ?>
            <tr><td colspan="12" class="text-center">Tidak ada data Master Anggaran pada filter ini.</td></tr>
            <?php endif; ?>
            <tr class="total-row">
                <td colspan="6" class="text-right">TOTAL</td>
                <td class="text-right"><?= number_format($s_in, 0, '', '') ?></td>
                <td></td>
                <td class="text-right"><?= number_format($s_peng, 0, '', '') ?></td>
                <td class="text-right"><?= number_format($s_real, 0, '', '') ?></td>
                <td class="text-right"><?= number_format($s_bal, 0, '', '') ?></td>
                <td></td>
            </tr>
        </tbody>
    </table>
</body>
</html>
<?php exit; ?>
