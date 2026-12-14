<?php
require_once __DIR__ . '/../dist/config/config.php';
require_once __DIR__ . '/../dist/config/auth_helper.php';
require_once __DIR__ . '/realisasi_report_helper.php';

$auth = new AuthHelper($conn);
if (!$auth->isLoggedIn()) {
    header("Location: ../login.php");
    exit();
}
$auth->requirePermission('report_ppx', 'read');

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

// Dropdown Cabang
$cabang_list = [];
$cq = mysqli_query($conn, "SELECT nama_cabang FROM master_cabang ORDER BY nama_cabang ASC");
if ($cq) while ($c = mysqli_fetch_assoc($cq)) $cabang_list[] = $c['nama_cabang'];

// Dropdown Tipe Anggaran / Sumber Kas
$tipe_list = [];
$tq = mysqli_query($conn, "SELECT DISTINCT tipe_anggaran FROM ppx_monthly_budget WHERE tipe_anggaran IS NOT NULL AND tipe_anggaran <> '' ORDER BY tipe_anggaran ASC");
if ($tq) while ($t = mysqli_fetch_assoc($tq)) $tipe_list[] = $t['tipe_anggaran'];

// Dropdown Tahun
$tahun_set = [(int)date('Y'), (int)date('Y') + 1];
$yq = mysqli_query($conn, "SELECT DISTINCT YEAR(tanggal_realisasi) AS thn FROM ppx_realisasi_detail2 WHERE tanggal_realisasi IS NOT NULL");
if ($yq) while ($y = mysqli_fetch_assoc($yq)) if ($y['thn']) $tahun_set[] = (int)$y['thn'];
$list_tahun = array_values(array_unique($tahun_set));
rsort($list_tahun);

$judul_sub = 'DATA PETTY CASH ' . strtoupper($filter_tipe ?: ($filter_cabang ? 'CABANG ' . $filter_cabang : 'REALISASI KAS (BKK/BKM)'));
$periode_lbl = ($filter_bulan === 'all' ? 'Semua Bulan ' : ($daftar_bulan[str_pad($filter_bulan, 2, '0', STR_PAD_LEFT)] . ' ')) . $filter_tahun;

function rep_fmt_rp($v): string {
    return number_format((float)$v, 0, ',', '.');
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Laporan Realisasi Kas (BKK/BKM) - DF GROUP</title>
    <link rel="icon" href="../assets/img/dua.png" type="image/png">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <link rel="stylesheet" href="../assets/plugins/datatables/datatables.min.css">
    <style>
        .stat-card { border-radius: 10px; border: 1px solid #e2e8f0; background: #fff; padding: 14px 18px; }
        .stat-lbl  { font-size: 11.5px; font-weight: 700; text-transform: uppercase; color: #64748b; }
        .stat-val  { font-size: 18px; font-weight: 800; margin-top: 4px; }
        .tbl-petty th {
            font-size: 11.5px; font-weight: 700; text-transform: uppercase;
            border: 1px solid #cbd5e1 !important; vertical-align: middle !important; white-space: nowrap;
        }
        .tbl-petty td { font-size: 12.5px; border: 1px solid #e2e8f0 !important; vertical-align: middle !important; }
        .th-blue   { background: #0070c0 !important; color: #fff !important; }
        .th-green  { background: #00e600 !important; color: #0f172a !important; }
        .th-orange { background: #ff7f27 !important; color: #0f172a !important; }
        .badge-mk-m { background: #bbf7d0; color: #166534; font-weight: 800; padding: 3px 10px; border-radius: 4px; display: inline-block; }
        .badge-mk-k { background: #fecaca; color: #991b1b; font-weight: 800; padding: 3px 10px; border-radius: 4px; display: inline-block; }
        .badge-rutin { background: #fef08a; color: #854d0e; font-weight: 700; padding: 3px 8px; border-radius: 4px; font-size: 11.5px; }
        .badge-nonrutin { background: #dcfce7; color: #166534; font-weight: 700; padding: 3px 8px; border-radius: 4px; font-size: 11.5px; }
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
            <!-- Header -->
            <div class="page-header">
                <div class="row align-items-center">
                    <div class="col">
                        <h3 class="page-title font-weight-bold text-dark">
                            <i class="fas fa-cash-register text-success mr-2"></i> Laporan Realisasi Kas (BKK / BKM)
                        </h3>
                        <ul class="breadcrumb">
                            <li class="breadcrumb-item"><a href="../index.php">Dashboard</a></li>
                            <li class="breadcrumb-item active">Laporan Realisasi Kas</li>
                        </ul>
                    </div>
                    <div class="col-auto">
                        <a href="export_excel_realisasi.php?<?= http_build_query($_GET) ?>" target="_blank" class="btn btn-success btn-sm font-weight-bold">
                            <i class="fas fa-file-excel mr-1"></i> Export Excel (Petty Cash)
                        </a>
                    </div>
                </div>
            </div>

            <!-- Filter Card -->
            <div class="card border-0 shadow-sm mb-3">
                <div class="card-body py-3">
                    <form method="GET" action="report_realisasi.php" class="form-row align-items-end">
                        <div class="col-md-2 col-sm-6 mb-2">
                            <label class="small font-weight-bold mb-1">Bulan</label>
                            <select name="bulan" class="form-control form-control-sm">
                                <option value="all" <?= $filter_bulan === 'all' ? 'selected' : '' ?>>-- Semua Bulan --</option>
                                <?php foreach ($daftar_bulan as $num => $nm): ?>
                                    <option value="<?= $num ?>" <?= ($filter_bulan !== 'all' && str_pad($filter_bulan, 2, '0', STR_PAD_LEFT) === $num) ? 'selected' : '' ?>><?= $nm ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-1 col-sm-6 mb-2">
                            <label class="small font-weight-bold mb-1">Tahun</label>
                            <select name="tahun" class="form-control form-control-sm">
                                <?php foreach ($list_tahun as $thn): ?>
                                    <option value="<?= $thn ?>" <?= ((int)$filter_tahun === (int)$thn) ? 'selected' : '' ?>><?= $thn ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-2 col-sm-6 mb-2">
                            <label class="small font-weight-bold mb-1">Cabang</label>
                            <select name="cabang" class="form-control form-control-sm">
                                <option value="">-- Semua Cabang --</option>
                                <?php foreach ($cabang_list as $cb): ?>
                                    <option value="<?= htmlspecialchars($cb) ?>" <?= $filter_cabang === $cb ? 'selected' : '' ?>><?= htmlspecialchars($cb) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-2 col-sm-6 mb-2">
                            <label class="small font-weight-bold mb-1">Tipe Kas / Anggaran</label>
                            <select name="tipe_anggaran" class="form-control form-control-sm">
                                <option value="">-- Semua Kas --</option>
                                <?php foreach ($tipe_list as $tp): ?>
                                    <option value="<?= htmlspecialchars($tp) ?>" <?= $filter_tipe === $tp ? 'selected' : '' ?>><?= htmlspecialchars($tp) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-2 col-sm-6 mb-2">
                            <label class="small font-weight-bold mb-1">Jenis (M / K)</label>
                            <select name="jenis" class="form-control form-control-sm">
                                <option value="">Semua (BKM &amp; BKK)</option>
                                <option value="BKM" <?= $filter_jenis === 'BKM' ? 'selected' : '' ?>>Kas Masuk (M / BKM)</option>
                                <option value="BKK" <?= $filter_jenis === 'BKK' ? 'selected' : '' ?>>Kas Keluar (K / BKK)</option>
                            </select>
                        </div>
                        <div class="col-md-1 col-sm-6 mb-2">
                            <label class="small font-weight-bold mb-1">Status</label>
                            <select name="status" class="form-control form-control-sm">
                                <option value="Disetujui" <?= $filter_status === 'Disetujui' ? 'selected' : '' ?>>Disetujui</option>
                                <option value="all" <?= $filter_status === 'all' ? 'selected' : '' ?>>Semua</option>
                                <option value="Menunggu Approval" <?= $filter_status === 'Menunggu Approval' ? 'selected' : '' ?>>Menunggu</option>
                            </select>
                        </div>
                        <div class="col-md-2 col-sm-12 mb-2 d-flex" style="gap: 6px;">
                            <button type="submit" class="btn btn-primary btn-sm flex-fill font-weight-bold">
                                <i class="fas fa-search mr-1"></i> Tampilkan
                            </button>
                            <a href="report_realisasi.php" class="btn btn-light border btn-sm" title="Reset"><i class="fas fa-undo"></i></a>
                        </div>
                    </form>
                </div>
            </div>

            <!-- Ringkasan Saldo -->
            <div class="row mb-3">
                <div class="col-md-3 col-6 mb-2">
                    <div class="stat-card">
                        <div class="stat-lbl">Saldo Awal Periode</div>
                        <div class="stat-val text-dark">Rp <?= rep_fmt_rp($data['saldo_awal']) ?></div>
                    </div>
                </div>
                <div class="col-md-3 col-6 mb-2">
                    <div class="stat-card">
                        <div class="stat-lbl">Total Kas Masuk (M)</div>
                        <div class="stat-val text-success">Rp <?= rep_fmt_rp($data['tot_masuk']) ?></div>
                    </div>
                </div>
                <div class="col-md-3 col-6 mb-2">
                    <div class="stat-card">
                        <div class="stat-lbl">Total Kas Keluar (K)</div>
                        <div class="stat-val text-danger">Rp <?= rep_fmt_rp($data['tot_keluar']) ?></div>
                    </div>
                </div>
                <div class="col-md-3 col-6 mb-2">
                    <div class="stat-card">
                        <div class="stat-lbl">Saldo Akhir</div>
                        <div class="stat-val text-primary">Rp <?= rep_fmt_rp($data['saldo_akhir']) ?></div>
                    </div>
                </div>
            </div>

            <!-- Tabel Petty Cash sesuai Template Excel -->
            <div class="card border-0 shadow-sm">
                <div class="card-header bg-white py-3">
                    <div class="font-weight-bold" style="color: #d97706; font-size: 13.5px;">PT. DUA FARMA MAHAKARSA</div>
                    <div class="font-weight-bold text-dark" style="font-size: 14px;"><?= htmlspecialchars($judul_sub) ?></div>
                    <div class="small font-weight-bold text-muted"><?= htmlspecialchars($periode_lbl) ?></div>
                </div>
                <div class="card-body p-3">
                    <table id="pettyCashReportTable" class="table table-sm table-hover tbl-petty mb-0" style="width:100%">
                        <thead>
                            <tr>
                                <th class="text-center th-blue">NO TRX</th>
                                <th class="text-center th-green">TANGGAL</th>
                                <th class="text-center th-orange">NO AKUN</th>
                                <th class="th-green">NAMA AKUN</th>
                                <th class="th-green">DESKRIPSI</th>
                                <th class="th-green">PIC</th>
                                <th class="th-green">CABANG</th>
                                <th class="th-green">LAWAN TRANSAKSI</th>
                                <th class="text-center th-green">QTY</th>
                                <th class="text-right th-green">HARGA</th>
                                <th class="text-right th-orange">TOTAL HARGA</th>
                                <th class="text-center th-green">RUTIN / NON RUTIN</th>
                                <th class="text-center th-green">M / K</th>
                                <th class="text-right th-orange">KAS MASUK</th>
                                <th class="text-right th-orange">KAS KELUAR</th>
                                <th class="text-right th-orange">SALDO</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($rows as $r): ?>
                            <tr class="<?= !empty($r['is_opening']) ? 'table-warning font-weight-bold' : '' ?>">
                                <td class="text-center font-weight-bold"><?= (int)$r['no_trx'] ?></td>
                                <td class="text-center" style="white-space:nowrap;"><?= htmlspecialchars($r['tanggal_disp']) ?></td>
                                <td class="font-monospace text-center" style="white-space:nowrap;"><?= htmlspecialchars($r['no_akun']) ?></td>
                                <td style="white-space:nowrap;"><?= htmlspecialchars($r['nama_akun']) ?></td>
                                <td title="<?= htmlspecialchars($r['no_realisasi']) ?>">
                                    <?= htmlspecialchars($r['deskripsi']) ?>
                                    <?php if ($r['no_realisasi'] !== '-'): ?>
                                        <div class="small text-muted font-monospace" style="font-size:10.5px;"><?= htmlspecialchars($r['no_realisasi']) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td><?= htmlspecialchars($r['pic']) ?></td>
                                <td><?= htmlspecialchars($r['cabang']) ?></td>
                                <td><?= htmlspecialchars($r['lawan_transaksi']) ?></td>
                                <td class="text-center"><?= (int)$r['qty'] ?></td>
                                <td class="text-right" style="white-space:nowrap;"><?= rep_fmt_rp($r['harga']) ?></td>
                                <td class="text-right font-weight-bold" style="white-space:nowrap;"><?= rep_fmt_rp($r['total_harga']) ?></td>
                                <td class="text-center">
                                    <span class="<?= $r['rutin'] === 'Rutin' ? 'badge-rutin' : 'badge-nonrutin' ?>"><?= $r['rutin'] ?></span>
                                </td>
                                <td class="text-center">
                                    <span class="<?= $r['mk'] === 'M' ? 'badge-mk-m' : 'badge-mk-k' ?>"><?= $r['mk'] ?></span>
                                </td>
                                <td class="text-right font-weight-bold <?= $r['kas_masuk'] > 0 ? 'text-success' : 'text-muted' ?>" style="white-space:nowrap;">
                                    <?= $r['kas_masuk'] > 0 ? rep_fmt_rp($r['kas_masuk']) : '0' ?>
                                </td>
                                <td class="text-right font-weight-bold <?= $r['kas_keluar'] > 0 ? 'text-danger' : 'text-muted' ?>" style="white-space:nowrap;">
                                    <?= $r['kas_keluar'] > 0 ? rep_fmt_rp($r['kas_keluar']) : '-' ?>
                                </td>
                                <td class="text-right font-weight-bold text-dark" style="white-space:nowrap;">
                                    <?= rep_fmt_rp($r['saldo']) ?>
                                </td>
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
                $('#pettyCashReportTable').DataTable({
                    pageLength: 25,
                    lengthMenu: [[10, 25, 50, 100, -1], [10, 25, 50, 100, "Semua"]],
                    ordering: false,
                    dom: "<'row align-items-center mb-2'<'col-sm-12 col-md-6'l><'col-sm-12 col-md-6'f>><'table-responsive'tr><'row align-items-center mt-2'<'col-sm-12 col-md-5'i><'col-sm-12 col-md-7'p>>",
                    language: {
                        lengthMenu: "Tampilkan _MENU_ baris",
                        search: "Cari:",
                        emptyTable: "Belum ada transaksi realisasi kas pada periode / filter ini",
                        zeroRecords: "Data tidak ditemukan",
                        info: "Menampilkan _START_ - _END_ dari _TOTAL_ transaksi",
                        infoEmpty: "Tidak ada data",
                        paginate: { next: "&raquo;", previous: "&laquo;" }
                    }
                });
            }
        });
    </script>
</body>
</html>
