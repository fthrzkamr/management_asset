<?php
require_once __DIR__ . '/../dist/config/config.php';
require_once __DIR__ . '/../dist/config/auth_helper.php';
require_once __DIR__ . '/realisasi_report_helper.php';

$auth = new AuthHelper($conn);
if (!$auth->isLoggedIn() || !$auth->hasPermission('report_ppx', 'read')) {
    die("Akses ditolak.");
}

$daftar_bulan = [
    '01' => 'Januari', '02' => 'Februari', '03' => 'Maret', '04' => 'April',
    '05' => 'Mei', '06' => 'Juni', '07' => 'Juli', '08' => 'Agustus',
    '09' => 'September', '10' => 'Oktober', '11' => 'November', '12' => 'Desember'
];

$filter_bulan  = isset($_GET['bulan']) ? trim($_GET['bulan']) : date('m');
$filter_tahun  = isset($_GET['tahun']) ? trim($_GET['tahun']) : date('Y');
$filter_cabang = isset($_GET['cabang']) ? trim($_GET['cabang']) : '';
$filter_tipe   = isset($_GET['tipe_anggaran']) ? trim($_GET['tipe_anggaran']) : '';
$filter_jenis  = isset($_GET['jenis']) ? trim($_GET['jenis']) : '';
$filter_status = isset($_GET['status']) ? trim($_GET['status']) : 'Disetujui';

$data = report_realisasi_load_data($conn, $auth, [
    'bulan'         => $filter_bulan,
    'tahun'         => $filter_tahun,
    'cabang'        => $filter_cabang,
    'tipe_anggaran' => $filter_tipe,
    'jenis'         => $filter_jenis,
    'status'        => $filter_status,
]);
$rows = $data['rows'];

$judul_sub = 'DATA PETTY CASH ' . strtoupper($filter_tipe ?: ($filter_cabang ? 'CABANG ' . $filter_cabang : 'REALISASI KAS (BKK/BKM)'));
$periode_lbl = ($filter_bulan === 'all' ? 'Semua Bulan ' : ($daftar_bulan[str_pad($filter_bulan, 2, '0', STR_PAD_LEFT)] . ' ')) . $filter_tahun;

$filename = 'Laporan_Realisasi_Petty_Cash_' . date('Ymd_His') . '.xls';
header('Content-Type: application/vnd.ms-excel; charset=UTF-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Pragma: no-cache');
header('Expires: 0');
echo "\xEF\xBB\xBF";
?>
<html xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:x="urn:schemas-microsoft-com:office:excel" xmlns="http://www.w3.org/TR/REC-html40">
<head>
    <meta charset="UTF-8">
    <style>
        body { font-family: Calibri, Arial, sans-serif; font-size: 11px; }
        table { border-collapse: collapse; width: 100%; }
        th, td { border: 1px solid #000; padding: 5px 7px; }
        .th-blue   { background-color: #0070c0; color: #ffffff; font-weight: bold; text-align: center; }
        .th-green  { background-color: #00ff00; color: #000000; font-weight: bold; text-align: center; }
        .th-orange { background-color: #ff9900; color: #000000; font-weight: bold; text-align: center; }
        .text-center { text-align: center; }
        .text-right  { text-align: right; }
        .mk-m { background-color: #c6efce; color: #006100; font-weight: bold; text-align: center; }
        .mk-k { background-color: #ffc7ce; color: #9c0006; font-weight: bold; text-align: center; }
        .total-row { background-color: #fff2cc; font-weight: bold; }
    </style>
</head>
<body>
    <div style="color:#c65911; font-weight:bold; font-size:13px;">PT. DUA FARMA MAHAKARSA</div>
    <div style="font-weight:bold; font-size:12px;"><?= htmlspecialchars($judul_sub) ?></div>
    <div style="font-weight:bold; font-size:11px; margin-bottom:10px;"><?= htmlspecialchars($periode_lbl) ?></div>

    <table>
        <thead>
            <tr>
                <th class="th-blue">NO TRX</th>
                <th class="th-green">TANGGAL</th>
                <th class="th-orange">NO AKUN</th>
                <th class="th-green">NAMA AKUN</th>
                <th class="th-green">DESKRIPSI</th>
                <th class="th-green">PIC</th>
                <th class="th-green">CABANG</th>
                <th class="th-green">LAWAN TRANSAKSI</th>
                <th class="th-green">QTY</th>
                <th class="th-green">HARGA</th>
                <th class="th-orange">TOTAL HARGA</th>
                <th class="th-green">RUTIN / NON RUTIN</th>
                <th class="th-green">KAS MASUK / KAS KELUAR ( M / K )</th>
                <th class="th-orange">KAS MASUK</th>
                <th class="th-orange">KAS KELUAR</th>
                <th class="th-orange">SALDO</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($rows as $r): ?>
            <tr>
                <td class="text-center"><?= (int)$r['no_trx'] ?></td>
                <td class="text-center"><?= htmlspecialchars($r['tanggal_disp']) ?></td>
                <td class="text-center"><?= htmlspecialchars($r['no_akun']) ?></td>
                <td><?= htmlspecialchars($r['nama_akun']) ?></td>
                <td><?= htmlspecialchars($r['deskripsi']) ?></td>
                <td><?= htmlspecialchars($r['pic']) ?></td>
                <td><?= htmlspecialchars($r['cabang']) ?></td>
                <td><?= htmlspecialchars($r['lawan_transaksi']) ?></td>
                <td class="text-center"><?= (int)$r['qty'] ?></td>
                <td class="text-right"><?= number_format((float)$r['harga'], 0, '', '') ?></td>
                <td class="text-right"><?= number_format((float)$r['total_harga'], 0, '', '') ?></td>
                <td class="text-center"><?= htmlspecialchars($r['rutin']) ?></td>
                <td class="<?= $r['mk'] === 'M' ? 'mk-m' : 'mk-k' ?>"><?= $r['mk'] ?></td>
                <td class="text-right"><?= $r['kas_masuk'] > 0 ? number_format((float)$r['kas_masuk'], 0, '', '') : '0' ?></td>
                <td class="text-right"><?= $r['kas_keluar'] > 0 ? number_format((float)$r['kas_keluar'], 0, '', '') : '-' ?></td>
                <td class="text-right"><?= number_format((float)$r['saldo'], 0, '', '') ?></td>
            </tr>
            <?php endforeach; ?>
            <?php if (empty($rows)): ?>
            <tr><td colspan="16" class="text-center">Tidak ada data transaksi realisasi kas pada filter ini.</td></tr>
            <?php endif; ?>
            <tr class="total-row">
                <td colspan="13" class="text-right">TOTAL / SALDO AKHIR</td>
                <td class="text-right"><?= number_format((float)$data['tot_masuk'], 0, '', '') ?></td>
                <td class="text-right"><?= number_format((float)$data['tot_keluar'], 0, '', '') ?></td>
                <td class="text-right"><?= number_format((float)$data['saldo_akhir'], 0, '', '') ?></td>
            </tr>
        </tbody>
    </table>
</body>
</html>
<?php exit; ?>
