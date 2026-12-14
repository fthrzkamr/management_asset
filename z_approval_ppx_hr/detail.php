<?php
// filepath: c:\xampp\htdocs\asset_dfm\z_approval_ppx_hr\detail.php
require_once __DIR__ . '/../dist/config/config.php';
require_once __DIR__ . '/../dist/config/auth_helper.php';



$auth = new AuthHelper($conn);

if (!$auth->isLoggedIn()) {
    header("Location: ../login.php");
    exit();
}

if (!$auth->hasPermission('approval_ppx_hr', 'approve') && !$auth->canReadOrApprovePPX()) {
    $auth->requirePermission('approval_ppx_hr', 'approve');
}

if (!isset($_GET['no_ppx'])) {
    header("Location: dashboard.php");
    exit();
}

$no_ppx = mysqli_real_escape_string($conn, $_GET['no_ppx']);

// Get PPX data
$query = "SELECT pr.*, 
          d.nama_divisi,
          dep.nama_departemen,
          u.nama_user as nama_pengaju
          FROM ppx_request pr
          LEFT JOIN divisi d ON pr.divisi = d.id_divisi
          LEFT JOIN departemen dep ON pr.departemen = dep.id_departemen
          LEFT JOIN user_dfm u ON pr.user_id = u.id_user
          WHERE pr.no_ppx = '$no_ppx'";
          
$result = mysqli_query($conn, $query);
if (!$result || mysqli_num_rows($result) === 0) {
    $_SESSION['error'] = 'PPX tidak ditemukan!';
    header("Location: dashboard.php");
    exit();
}

$ppx = mysqli_fetch_assoc($result);

// Get items
$items_query = "SELECT * FROM ppx_request_detail WHERE no_ppx = '$no_ppx' ORDER BY no_ppx_detail";
$items_result = mysqli_query($conn, $items_query);

// Get realisasi if exists
$realisasi_query = "SELECT * FROM ppx_realisasi WHERE no_ppx = '$no_ppx' ORDER BY tanggal_realisasi DESC";
$realisasi_result = mysqli_query($conn, $realisasi_query);
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Detail PPX - <?= htmlspecialchars($no_ppx) ?></title>
    <link rel="icon" href="../assets/img/dua.png" type="image/png">
    <?php
    $layout_dir = realpath(__DIR__ . '/../layouts');
    if ($layout_dir && file_exists($layout_dir . '/header_css.php')) {
        include $layout_dir . '/header_css.php';
    }
    ?>
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
</head>
<body>
<div class="main-wrapper">
    <?php
    if ($layout_dir && file_exists($layout_dir . '/navbar.php')) {
        include $layout_dir . '/navbar.php';
    }
    ?>

    <div class="page-wrapper">
        <div class="content container-fluid">
            <div class="page-header">
                <div class="row align-items-center">
                    <div class="col">
                        <h3 class="page-title mb-2">Detail PPX</h3>
                        <ul class="breadcrumb mb-2">
                            <li class="breadcrumb-item"><a href="../index.php">Dashboard</a></li>
                            <li class="breadcrumb-item"><a href="dashboard.php">Approval PPX HR</a></li>
                            <li class="breadcrumb-item active"><?= htmlspecialchars($ppx['no_ppx']) ?></li>
                        </ul>
                    </div>
                </div>
            </div>

            <div class="row">
                <div class="col-md-12">
                    <div class="card">
                        <div class="card-header">
                            <h4 class="card-title mb-0">Informasi PPX: <?= htmlspecialchars($ppx['no_ppx']) ?></h4>
                        </div>
                        <div class="card-body">
                            <div class="table-responsive">
                                <table class="table table-bordered">
                                    <tr>
                                        <th width="200">No PPX</th>
                                        <td><?= htmlspecialchars($ppx['no_ppx']) ?></td>
                                    </tr>
                                    <tr>
                                        <th>Tanggal Pengajuan</th>
                                        <td><?= date('d/m/Y', strtotime($ppx['tanggal_pengajuan'])) ?></td>
                                    </tr>
                                    <tr>
                                        <th>Nama PIC</th>
                                        <td><?= htmlspecialchars($ppx['nama_pic']) ?></td>
                                    </tr>
                                    <tr>
                                        <th>Jabatan</th>
                                        <td><?= htmlspecialchars($ppx['jabatan']) ?></td>
                                    </tr>
                                    <tr>
                                        <th>Divisi</th>
                                        <td><?= htmlspecialchars($ppx['nama_divisi'] ?? '-') ?></td>
                                    </tr>
                                    <tr>
                                        <th>Cabang</th>
                                        <td><?= htmlspecialchars($ppx['cabang']) ?></td>
                                    </tr>
                                    <tr>
                                        <th>Alasan Pengajuan</th>
                                        <td><?= nl2br(htmlspecialchars($ppx['alasan_pengajuan'])) ?></td>
                                    </tr>
                                    <tr>
                                        <th>Status</th>
                                        <td>
                                            <span class="badge badge-<?= $ppx['status'] === 'Selesai' ? 'success' : 'warning' ?>">
                                                <?= htmlspecialchars($ppx['status']) ?>
                                            </span>
                                        </td>
                                    </tr>
                                </table>
                            </div>

                            <h5 class="mt-4 mb-2 font-weight-bold">Detail Item</h5>
                            <div class="table-responsive">
                                <table class="table table-bordered table-striped">
                                    <thead>
                                        <tr>
                                            <th>No</th>
                                            <th>No Akun</th>
                                            <th>Rincian</th>
                                            <th>Jumlah</th>
                                            <th>Satuan</th>
                                            <th>Harga Satuan</th>
                                            <th>Total</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php 
                                        $no = 1;
                                        $grand_total = 0;
                                        if ($items_result) while ($item = mysqli_fetch_assoc($items_result)): 
                                            $grand_total += (float)$item['total_harga'];
                                        ?>
                                            <tr>
                                                <td><?= $no++ ?></td>
                                                <td><?= htmlspecialchars($item['no_akun']) ?></td>
                                                <td><?= htmlspecialchars($item['rincian']) ?></td>
                                                <td><?= $item['jumlah'] ?></td>
                                                <td><?= htmlspecialchars($item['satuan']) ?></td>
                                                <td>Rp <?= number_format((float)$item['harga_satuan'], 0, ',', '.') ?></td>
                                                <td>Rp <?= number_format((float)$item['total_harga'], 0, ',', '.') ?></td>
                                            </tr>
                                        <?php endwhile; ?>
                                        <tr>
                                            <th colspan="6" class="text-right">Grand Total:</th>
                                            <th>Rp <?= number_format($grand_total, 0, ',', '.') ?></th>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>

                            <?php if ($realisasi_result && mysqli_num_rows($realisasi_result) > 0): ?>
                                <h5 class="mt-4 mb-2 font-weight-bold">Realisasi</h5>
                                <div class="table-responsive">
                                    <table class="table table-bordered">
                                        <thead>
                                            <tr>
                                                <th>Tanggal</th>
                                                <th>Nominal</th>
                                                <th>Keterangan</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php while ($real = mysqli_fetch_assoc($realisasi_result)): ?>
                                                <tr>
                                                    <td><?= !empty($real['tanggal_realisasi']) ? date('d/m/Y', strtotime($real['tanggal_realisasi'])) : '-' ?></td>
                                                    <td>Rp <?= number_format((float)($real['total_realisasi'] ?? 0), 0, ',', '.') ?></td>
                                                    <td><?= htmlspecialchars($real['keterangan_realisasi'] ?? ($real['keperluan'] ?? '-')) ?></td>
                                                </tr>
                                            <?php endwhile; ?>
                                        </tbody>
                                    </table>
                                </div>
                            <?php endif; ?>
                        </div>
                        <div class="card-footer">
                            <a href="dashboard.php" class="btn btn-secondary">
                                <i class="fas fa-arrow-left"></i> Kembali
                            </a>
                            <a href="print_laporan.php?no_ppx=<?= urlencode($no_ppx) ?>" 
                               class="btn btn-primary" target="_blank">
                                <i class="fas fa-print"></i> Print
                            </a>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    <?php include '../layouts/footer.php'; ?>
</body>
</html>
